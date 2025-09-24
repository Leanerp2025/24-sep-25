<?php
session_start();
header('Content-Type: application/json');
ini_set('display_errors', '0');

if (!isset($_SESSION['loggedin'])) {
    echo json_encode(['success' => false, 'error' => 'User not logged in.']);
    exit;
}

$conn = require 'db.php';
$dbAvailable = (bool)$conn;

// Load common path helpers if available
$paths = __DIR__ . '/paths.php';
if (file_exists($paths)) {
    require_once $paths;
}

$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody, true);
if (!is_array($data)) {
    $data = $_POST ?: [];
}

$videoId = isset($data['video_id']) ? (int)$data['video_id'] : null;
$oneDriveUrl = isset($data['oneDriveUrl']) ? trim((string)$data['oneDriveUrl']) : null;
$embedCode = isset($data['embed_code']) ? (string)$data['embed_code'] : '';
$cookieHeader = isset($data['cookie']) ? (string)$data['cookie'] : '';

if (!$videoId || !$oneDriveUrl) {
    echo json_encode(['success' => false, 'error' => 'Missing video_id or OneDrive URL.']);
    exit;
}

// Normalize URL
$oneDriveUrl = preg_replace('/\s+/', '', $oneDriveUrl);

// --- 1. Construct the direct download link ---
$downloadUrl = '';
$parsed = parse_url($oneDriveUrl);
$origin = isset($parsed['scheme'], $parsed['host']) ? ($parsed['scheme'] . '://' . $parsed['host']) : '';

if (strpos($oneDriveUrl, 'embed.aspx') !== false) {
    $downloadUrl = str_replace('embed.aspx', 'download.aspx', $oneDriveUrl);
} else if (preg_match('#/:v:/r/#', $oneDriveUrl) && $origin) {
    $path = isset($parsed['path']) ? $parsed['path'] : '';
    $serverRelative = preg_replace('#^/:v:/r/#', '/', $path);
    $sourceUrl = $origin . '/' . ltrim($serverRelative, '/');
    $downloadUrl = $origin . '/_layouts/15/download.aspx?SourceUrl=' . rawurlencode($sourceUrl);
} else {
    // Fallback to direct URL if we can't transform it
    $downloadUrl = $oneDriveUrl;
}

// --- 1b. Probe the URL via HEAD to ensure it is accessible and likely a video ---
$chHead = curl_init($downloadUrl);
curl_setopt($chHead, CURLOPT_NOBODY, true);
curl_setopt($chHead, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($chHead, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
curl_setopt($chHead, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($chHead, CURLOPT_HEADER, true);
curl_setopt($chHead, CURLOPT_RETURNTRANSFER, true);

// If cookies were provided, add them to the request
if (!empty($cookieHeader)) {
    curl_setopt($chHead, CURLOPT_COOKIE, $cookieHeader);
}

$headResponse = curl_exec($chHead);
$headStatus = curl_getinfo($chHead, CURLINFO_HTTP_CODE);
$contentType = curl_getinfo($chHead, CURLINFO_CONTENT_TYPE);
curl_close($chHead);

if ($headStatus >= 400 || !$headResponse) {
    echo json_encode([
        'success' => false, 
        'error' => 'The link is not accessible (status ' . $headStatus . '). It may require authentication.', 
        'auth_needed' => true
    ]);
    exit;
}

if ($contentType && stripos($contentType, 'text/html') !== false) {
    // If we received HTML after authentication cookies, it might be a different error or still an auth page
    echo json_encode([
        'success' => false, 
        'error' => 'The link returned an HTML page (likely a login page). The file may require authentication or a proper share link.',
        'auth_needed' => true
    ]);
    exit;
}

// --- 2. Create a temporary directory for the user's session ---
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

// --- 3. Download the video ---
$fileName = 'video_' . $videoId . '_' . time() . '.mp4';
$filePath = $tempDir . '/' . $fileName;

$fp = @fopen($filePath, 'w+b');
if ($fp === false) {
    echo json_encode(['success' => false, 'error' => 'Failed to open file for writing.']);
    exit;
}

$ch = curl_init($downloadUrl);
curl_setopt($ch, CURLOPT_TIMEOUT, 300);
curl_setopt($ch, CURLOPT_FILE, $fp);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_HEADER, false);

// If cookies were provided, add them to the request
if (!empty($cookieHeader)) {
    curl_setopt($ch, CURLOPT_COOKIE, $cookieHeader);
}

$curl_response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$contentLength = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
$curl_error = curl_error($ch);
curl_close($ch);
@fclose($fp);

// Check if we got anything reasonable 
if ($curl_response === false || $http_code >= 400 || $contentLength <= 0) {
    if (is_file($filePath)) { @unlink($filePath); }
    echo json_encode([
        'success' => false, 
        'error' => "Failed to download video. HTTP Status: $http_code. Content length: $contentLength. cURL Error: $curl_error", 
        'auth_needed' => true
    ]);
    exit;
}

// Check if the file actually contains video data (crude check)
$fileSize = filesize($filePath);
if ($fileSize < 10000) { // Less than 10KB is probably not a video
    $fileContents = file_get_contents($filePath);
    if (strpos($fileContents, '<!DOCTYPE html>') !== false) {
        @unlink($filePath);
        echo json_encode([
            'success' => false, 
            'error' => "Received HTML instead of video. Authentication may still be required.", 
            'auth_needed' => true
        ]);
        exit;
    }
}

// --- 4. Temp-only: do not persist to uploads_secure or update videos table ---

// --- 5. Store the temporary directory path in the session for cleanup on logout ---
if (function_exists('vc_store_session_temp_dir')) {
    vc_store_session_temp_dir();
} else {
    $_SESSION['temp_video_path'] = realpath($tempDir);
}

// --- 6. Return success and the path to the video file ---
$response = [
    'success' => true,
    'temp_video_url' => $filePath,
    'file_size' => filesize($filePath),
];

echo json_encode($response);

if ($dbAvailable) { $conn->close(); }