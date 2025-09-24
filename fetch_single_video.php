<?php
session_start();
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

$response = ['success' => false, 'error' => '', 'video' => null];

$video_id = $_GET['video_id'] ?? null;

if (!isset($_SESSION['loggedin'])) {
    $response['error'] = 'Not authenticated';
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}
$userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;

// --- ADDED LOGGING ---
error_log("fetch_single_video.php: Received video_id = " . var_export($video_id, true));
// --- END ADDED LOGGING ---

if (!$video_id) {
    $response['error'] = 'Video ID is required.';
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

$stmt = $conn->prepare("SELECT id, name, file_size, video_path FROM videos WHERE id = ? AND user_id = ?");

if ($stmt === false) {
    $response['error'] = 'Prepare failed: ' . $conn->error;
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

$stmt->bind_param("ii", $video_id, $userId);
$stmt->execute();
$result = $stmt->get_result();

// --- ADDED LOGGING ---
error_log("fetch_single_video.php: Query executed for video_id = " . $video_id . ". num_rows = " . $result->num_rows);
// --- END ADDED LOGGING ---

if ($result->num_rows > 0) {
    $response['video'] = $result->fetch_assoc();
    $response['success'] = true;
} else {
    $response['error'] = 'Video not found.';
}

$stmt->close();
$conn->close();

while (ob_get_level()) { ob_end_clean(); }
echo json_encode($response);
?>