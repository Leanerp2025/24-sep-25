<?php
session_start();

// Security check - only allow logged in users
if (!isset($_SESSION['loggedin'])) {
    header("HTTP/1.0 403 Forbidden");
    echo "Access denied";
    exit;
}

// Get the video path from the request
$filePath = isset($_GET['file']) ? $_GET['file'] : '';

// Validate path - must be within the temp directory to prevent directory traversal
if (empty($filePath) || strpos(realpath($filePath), realpath('temp/')) !== 0) {
    header("HTTP/1.0 404 Not Found");
    echo "File not found or invalid path";
    exit;
}

// Check if file exists
if (!file_exists($filePath)) {
    header("HTTP/1.0 404 Not Found");
    echo "File not found";
    exit;
}

// Get file info
$fileSize = filesize($filePath);
$fileInfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($fileInfo, $filePath) ?: 'video/mp4';
finfo_close($fileInfo);

// Set headers for video streaming
header("Content-Type: {$mimeType}");
header("Content-Length: {$fileSize}");
header("Content-Disposition: inline; filename=\"" . basename($filePath) . "\"");
header("Accept-Ranges: bytes");
header("X-Accel-Buffering: no");

// Handle range requests for video seeking
if (isset($_SERVER['HTTP_RANGE'])) {
    $range = substr($_SERVER['HTTP_RANGE'], 6);
    list($start, $end) = explode('-', $range);
    
    $end = empty($end) ? $fileSize - 1 : min(abs(intval($end)), $fileSize - 1);
    $start = empty($start) ? 0 : max(abs(intval($start)), 0);
    
    if ($start > $end || $start >= $fileSize || $end >= $fileSize) {
        header("HTTP/1.1 416 Requested Range Not Satisfiable");
        header("Content-Range: bytes */{$fileSize}");
        exit;
    }
    
    $length = $end - $start + 1;
    
    header("HTTP/1.1 206 Partial Content");
    header("Content-Length: {$length}");
    header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
    
    $fp = fopen($filePath, 'rb');
    fseek($fp, $start);
    $buffer = fread($fp, $length);
    fclose($fp);
    echo $buffer;
exit;
}

// If no range requested, output the whole file
readfile($filePath);