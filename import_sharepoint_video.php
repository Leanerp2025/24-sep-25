<?php
session_start();
header('Content-Type: application/json');
error_reporting(0);
ini_set('display_errors', '0');

// Log request for debugging
$logFile = 'sharepoint_import_log.txt';
$logData = [
    'time' => date('Y-m-d H:i:s'),
    'request' => $_SERVER['REQUEST_METHOD'],
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? 'none',
    'content_length' => $_SERVER['CONTENT_LENGTH'] ?? 0
];
file_put_contents($logFile, json_encode($logData) . "\n", FILE_APPEND);

// Security check
if (!isset($_SESSION['loggedin'])) {
    echo json_encode(['success' => false, 'error' => 'User not logged in.']);
    exit;
}

// Connect to database
$conn = require 'db.php';
$dbAvailable = (bool)$conn;
if (!$dbAvailable) {
    file_put_contents($logFile, "Database connection failed\n", FILE_APPEND);
}

// Handle both POST data and JSON input
$data = [];

// First try JSON input
$rawBody = file_get_contents('php://input');
if (!empty($rawBody)) {
    file_put_contents($logFile, "Raw input: " . substr($rawBody, 0, 100) . "\n", FILE_APPEND);
    $jsonData = json_decode($rawBody, true);
    if (is_array($jsonData)) {
        $data = $jsonData;
    } else {
        file_put_contents($logFile, "JSON decode failed\n", FILE_APPEND);
    }
}

// If no JSON data, fallback to POST
if (empty($data) && !empty($_POST)) {
    $data = $_POST;
}

// Extract data
$videoId = isset($data['video_id']) ? (int)$data['video_id'] : null;
$sharePointUrl = isset($data['sharepoint_url']) ? trim((string)$data['sharepoint_url']) : null;
$embedCode = isset($data['embed_code']) ? (string)$data['embed_code'] : '';

file_put_contents($logFile, "Extracted data: videoId=$videoId, url=" . (substr($sharePointUrl ?? '', 0, 30)) . "\n", FILE_APPEND);

if (!$videoId) {
    echo json_encode(['success' => false, 'error' => 'Missing video_id']);
    exit;
}

// Extract video name from URL or embed code
$videoName = '';

// First try from embed code title attribute
if (!empty($embedCode) && preg_match('/title="([^"]+)"/', $embedCode, $matches)) {
    $videoName = $matches[1];
    // Remove file extension if present
    $lastDotPos = strrpos($videoName, '.');
    if ($lastDotPos !== false) {
        $videoName = substr($videoName, 0, $lastDotPos);
    }
}

// If no title in embed code, try to extract from URL
if (!$videoName && !empty($sharePointUrl)) {
    // Extract filename from URL
    $urlParts = parse_url($sharePointUrl);
    if (isset($urlParts['path'])) {
        $pathParts = explode('/', $urlParts['path']);
        $lastPart = end($pathParts);
        if (!empty($lastPart)) {
            $videoName = urldecode($lastPart);
            // Remove file extension if present
            $lastDotPos = strrpos($videoName, '.');
            if ($lastDotPos !== false) {
                $videoName = substr($videoName, 0, $lastDotPos);
            }
        }
    }
}

// If still no name, use a generic name
if (!$videoName) {
    $videoName = 'SharePoint Video ' . date('Y-m-d');
}

file_put_contents($logFile, "Video name: $videoName\n", FILE_APPEND);

// Store in database if available
if ($dbAvailable) {
    try {
        // Update only the video name; do not set video_path to a URL
        $stmt = $conn->prepare("UPDATE videos SET name = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("si", $videoName, $videoId);
            $result = $stmt->execute();
            file_put_contents($logFile, "DB update result: " . ($result ? "success" : "fail") . "\n", FILE_APPEND);
            $stmt->close();
            
            // Also create a temp video file path for the response
            $tempDir = __DIR__ . '/temp/';
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0777, true);
            }
            $tempVideoPath = 'temp_onedrive_' . $videoId . '_' . uniqid() . '.mp4';
            
            // Store temp path in session for cleanup
            if (!isset($_SESSION['temp_video_paths'])) {
                $_SESSION['temp_video_paths'] = [];
            }
            $_SESSION['temp_video_paths'][] = $tempDir . $tempVideoPath;
            
            // No permanent copy; temp-only per requirements
        } else {
            file_put_contents($logFile, "Failed to prepare statement\n", FILE_APPEND);
        }
    } catch (Exception $e) {
        file_put_contents($logFile, "DB Exception: " . $e->getMessage() . "\n", FILE_APPEND);
    }
}

// Return the embed code and video name for the frontend to use
$response = [
    'success' => true,
    'video_name' => $videoName,
    'embed_code' => $embedCode ?: '',
    'sharepoint_url' => $sharePointUrl ?: '',
    'temp_video_url' => isset($tempVideoPath) ? $tempVideoPath : '',
    'message' => 'SharePoint video imported successfully'
];

echo json_encode($response);
file_put_contents($logFile, "Response: " . json_encode($response) . "\n\n", FILE_APPEND);

if ($dbAvailable) { 
    $conn->close(); 
}