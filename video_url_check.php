<?php
session_start();

// Ensure the user is logged in
if (!isset($_SESSION['loggedin'])) {
    header("HTTP/1.0 403 Forbidden");
    die("Access denied");
}

// Get the video URL from the request
$url = isset($_POST['video_url']) ? $_POST['video_url'] : '';

if (empty($url)) {
    header("HTTP/1.0 400 Bad Request");
    die("No URL provided");
}

// Create a response header
header('Content-Type: application/json');

// Create a temporary filename
$tempFile = tempnam(sys_get_temp_dir(), "proxy_");

// Initialize cURL
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 60); // 60 second timeout

// Set user agent to mimic a browser
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/96.0.4664.93 Safari/537.36');

// Write to the temporary file
$fp = fopen($tempFile, 'wb');
curl_setopt($ch, CURLOPT_FILE, $fp);

// Execute the request
$success = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$contentType = curl_getinfo($ch, CURLOPT_CONTENT_TYPE);
$error = curl_error($ch);
$contentLength = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);

// Close the file handle
fclose($fp);

// Close cURL
curl_close($ch);

// Create the response
$response = [
    'success' => $success && $httpCode >= 200 && $httpCode < 300,
    'http_code' => $httpCode,
    'content_type' => $contentType,
    'content_length' => $contentLength,
    'error' => $error
];

// If successful, read the first few bytes to verify it's a video
if ($response['success']) {
    $f = fopen($tempFile, 'rb');
    $header = fread($f, 12);
    fclose($f);
    
    // Check for common video file signatures
    $isMp4 = (strpos($header, 'ftyp') !== false);
    $isWebm = (substr($header, 0, 4) === "\x1A\x45\xDF\xA3");
    $isOgg = (substr($header, 0, 4) === 'OggS');
    
    $response['is_video_file'] = $isMp4 || $isWebm || $isOgg;
    $response['file_signature'] = bin2hex(substr($header, 0, 12));
    
    if (!$response['is_video_file'] && strpos($contentType, 'text/html') !== false) {
        // It's HTML, not a video
        $response['error'] = 'URL returned HTML content instead of a video file.';
        $response['success'] = false;
    }
}

// Clean up the temporary file
@unlink($tempFile);

// Output the response
echo json_encode($response);

