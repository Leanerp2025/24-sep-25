<?php
session_start();
header('Content-Type: application/json');
ini_set('display_errors', '0');

if (!isset($_SESSION['loggedin'])) {
    echo json_encode(['success' => false, 'error' => 'User not logged in.']);
    exit;
}

// Load common path helpers if available
$paths = __DIR__ . '/paths.php';
if (file_exists($paths)) {
    require_once $paths;
}

// Process direct video URL provided by the frontend after authentication
$videoId = isset($_POST['video_id']) ? (int)$_POST['video_id'] : null;
$directVideoUrl = isset($_POST['direct_video_url']) ? $_POST['direct_video_url'] : null;

if (!$videoId || !$directVideoUrl) {
    echo json_encode(['success' => false, 'error' => 'Missing video_id or direct video URL.']);
    exit;
}

$conn = require 'db.php';
$dbAvailable = (bool)$conn;

// Create a temporary directory for the user's session on Desktop (fallback to project temp if helper missing)
if (function_exists('vc_get_session_temp_dir')) {
    $tempDir = vc_get_session_temp_dir();
} else {
    $tempDir = 'temp/' . session_id();
    if (!is_dir($tempDir)) {
        if (!mkdir($tempDir, 0777, true)) {
            echo json_encode(['success' => false, 'error' => 'Failed to create temporary directory.']);
            exit;
        }
    }
}

// Generate a unique filename for the downloaded video
$fileName = 'video_' . $videoId . '_' . time() . '.mp4';
$filePath = $tempDir . '/' . $fileName;

// Open file handle for writing
$fp = @fopen($filePath, 'w+b');
if ($fp === false) {
    echo json_encode(['success' => false, 'error' => 'Failed to open file for writing.']);
    exit;
}

// Initialize cURL to download the video using the direct URL
$ch = curl_init($directVideoUrl);
curl_setopt($ch, CURLOPT_TIMEOUT, 300); // 5 minutes timeout
curl_setopt($ch, CURLOPT_FILE, $fp);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_HEADER, false);

// Try adding additional headers that might help with authentication
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Accept: video/webm,video/mp4,video/*,*/*',
    'Accept-Language: en-US,en;q=0.9',
    'Origin: ' . parse_url($directVideoUrl, PHP_URL_SCHEME) . '://' . parse_url($directVideoUrl, PHP_URL_HOST),
    'Referer: ' . $directVideoUrl
]);

// Set referer to the video URL to help with authentication
curl_setopt($ch, CURLOPT_REFERER, $directVideoUrl);

// Execute the download
$curl_response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$contentLength = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
$curl_error = curl_error($ch);
curl_close($ch);
@fclose($fp);

// Check if download was successful
if ($curl_response === false || $http_code >= 400) {
    if (is_file($filePath)) { @unlink($filePath); }
    echo json_encode(['success' => false, 'error' => "Failed to download video. HTTP Status: $http_code. cURL Error: $curl_error"]);
    exit;
}

// Check if the file actually contains video data (simple size check)
$fileSize = filesize($filePath);
if ($fileSize < 10000) { // Less than 10KB is probably not a video
    @unlink($filePath);
    echo json_encode(['success' => false, 'error' => "Downloaded file is too small ($fileSize bytes). It's likely not a valid video."]);
    exit;
}

// Temp-only: Do not persist into uploads_secure or update videos table

// Store the temporary directory path in the session for cleanup on logout
if (function_exists('vc_store_session_temp_dir')) {
    vc_store_session_temp_dir();
} else {
    $_SESSION['temp_video_path'] = realpath($tempDir);
}

// Return success and the path to the video file
echo json_encode([
    'success' => true,
    'temp_video_url' => $filePath,
    'file_size' => $fileSize,
    'message' => 'Video downloaded successfully from direct URL.'
]);

if ($dbAvailable) { $conn->close(); }
