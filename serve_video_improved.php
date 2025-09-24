<?php
session_start();
error_log("serve_video.php - Session ID: " . session_id());

// Enable error display for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Log request details
error_log("Request: " . $_SERVER['REQUEST_URI']);
error_log("GET params: " . json_encode($_GET));

// Security check - only allow logged in users
if (!isset($_SESSION['loggedin'])) {
    header("HTTP/1.0 403 Forbidden");
    echo "Access denied - not logged in";
    error_log("serve_video.php - Access denied - not logged in");
    exit;
}

// Load Desktop path helpers if present
$paths = __DIR__ . '/paths.php';
if (file_exists($paths)) {
    require_once $paths;
}

// Get the video path from the request
$filePath = isset($_GET['file']) ? $_GET['file'] : '';
error_log("serve_video.php - File path requested: " . $filePath);

// Validate path - must be within the session temp directory to prevent directory traversal
if (function_exists('vc_get_session_temp_dir')) {
    $tempDir = vc_get_session_temp_dir();
} else {
    $tempDir = 'temp/' . session_id();
}
$realTempDir = realpath($tempDir) ?: $tempDir;
$realFilePath = realpath($filePath);

error_log("serve_video.php - Real temp dir: " . $realTempDir);
error_log("serve_video.php - Real file path: " . $realFilePath);

// Security check for directory traversal
if (empty($filePath) || !$realFilePath || (function_exists('vc_is_path_in_dir') ? !vc_is_path_in_dir($realFilePath, $realTempDir) : (strpos($realFilePath, rtrim($realTempDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0))) {
    header("HTTP/1.0 404 Not Found");
    echo "File not found or invalid path";
    error_log("serve_video.php - Invalid path or directory traversal attempt");
    exit;
}

// Check if file exists and is readable
if (!file_exists($filePath) || !is_readable($filePath)) {
    header("HTTP/1.0 404 Not Found");
    echo "File not found or not readable";
    error_log("serve_video.php - File doesn't exist or isn't readable: " . $filePath);
    exit;
}

// Get file info
$fileSize = filesize($filePath);
error_log("serve_video.php - File size: " . $fileSize);

// Determine MIME type
$fileInfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($fileInfo, $filePath);
finfo_close($fileInfo);

if (!$mimeType) {
    $mimeType = 'video/mp4'; // Default fallback
}

error_log("serve_video.php - MIME type: " . $mimeType);

// Sanitize the filename for Content-Disposition header
$filename = basename($filePath);
$sanitizedFilename = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $filename);

// Set headers for video streaming
header("Content-Type: {$mimeType}");
header("Content-Length: {$fileSize}");
header("Content-Disposition: inline; filename=\"{$sanitizedFilename}\"");
header("Accept-Ranges: bytes");
header("Cache-Control: max-age=2592000, public");
header("X-Accel-Buffering: no");
header("Access-Control-Allow-Origin: *");

// Handle range requests for video seeking
$start = 0;
$end = $fileSize - 1;
$length = $fileSize;

if (isset($_SERVER['HTTP_RANGE'])) {
    $range = $_SERVER['HTTP_RANGE'];
    error_log("serve_video.php - Range request: " . $range);
    
    if (preg_match('/bytes=(\d*)-(\d*)/', $range, $matches)) {
        $start = empty($matches[1]) ? 0 : intval($matches[1]);
        $end = empty($matches[2]) ? $fileSize - 1 : intval($matches[2]);
        
        // Validate range
        if ($start > $end || $start >= $fileSize || $end >= $fileSize) {
            header("HTTP/1.1 416 Requested Range Not Satisfiable");
            header("Content-Range: bytes */{$fileSize}");
            error_log("serve_video.php - Invalid range: start={$start}, end={$end}, fileSize={$fileSize}");
            exit;
        }
        
        $length = $end - $start + 1;
        
        header("HTTP/1.1 206 Partial Content");
        header("Content-Length: {$length}");
        header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
        error_log("serve_video.php - Serving range: {$start}-{$end}/{$fileSize}");
    } else {
        error_log("serve_video.php - Invalid range format: " . $range);
    }
}

// Open file and seek to the start position
$handle = @fopen($filePath, 'rb');
if (!$handle) {
    header("HTTP/1.0 500 Internal Server Error");
    echo "Failed to open file for reading";
    error_log("serve_video.php - Failed to open file for reading: " . $filePath);
    exit;
}

fseek($handle, $start);

// Output the file
$remaining = $length;
$bufferSize = 1024 * 8; // 8KB chunks
while (!feof($handle) && $remaining > 0) {
    $bytesToRead = min($bufferSize, $remaining);
    $buffer = fread($handle, $bytesToRead);
    echo $buffer;
    $bytesWritten = strlen($buffer);
    @ob_flush();
    flush();
    
    if ($bytesWritten === false) {
        error_log("serve_video.php - Error writing to output");
        break;
    }
    
    $remaining -= $bytesWritten;
}

fclose($handle);
error_log("serve_video.php - Successfully served video file");
exit;

