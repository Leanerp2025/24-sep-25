<?php
session_start();
require_once 'db.php';

// Ensure JSON-only response and suppress errors to avoid breaking JSON parsing on the client
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');

$response = ['success' => false, 'error' => '', 'improvements' => []];

$video_id = $_GET['video_id'] ?? null;

if (!isset($_SESSION['loggedin'])) {
    $response['error'] = 'Not authenticated';
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}
$userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;

if (!$video_id) {
    $response['error'] = 'Video ID is required.';
    // Clean any output buffer before emitting JSON
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

// Ensure the video belongs to the current user
$own = $conn->prepare("SELECT 1 FROM videos WHERE id = ? AND user_id = ? LIMIT 1");
$own->bind_param('ii', $video_id, $userId);
$own->execute();
$ownRes = $own->get_result();
if (!$ownRes || $ownRes->num_rows === 0) {
    $response['error'] = 'Not authorized for this video';
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}
$own->close();

// Ensure the table exists before preparing query
$tbl = @$conn->query("SHOW TABLES LIKE 'possible_improvements'");
if (!$tbl || $tbl->num_rows === 0) {
    // Table missing: return empty improvements gracefully
    $response['success'] = true;
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

$stmt = $conn->prepare("SELECT id, video_detail_id, cycle_number, improvement, type_of_benefits FROM possible_improvements WHERE video_id = ? ORDER BY id ASC");

if ($stmt === false) {
    $response['error'] = 'Prepare failed: ' . $conn->error;
    // Clean any output buffer before emitting JSON
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

$stmt->bind_param("i", $video_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    while($row = $result->fetch_assoc()) {
        $response['improvements'][] = $row;
    }
}

$response['success'] = true;

$stmt->close();
$conn->close();

// Clean any output buffer before emitting JSON
while (ob_get_level()) { ob_end_clean(); }
echo json_encode($response);
?>