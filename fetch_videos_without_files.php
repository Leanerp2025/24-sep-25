<?php
session_start();
require_once 'db.php';

header('Content-Type: application/json');

$response = ['success' => false, 'error' => '', 'videos' => []];

if (!isset($_SESSION['loggedin'])) {
    $response['error'] = 'Not authenticated';
    echo json_encode($response);
    exit;
}
$userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
if (!$userId) {
    $response['error'] = 'User not identified in session';
    echo json_encode($response);
    exit;
}

$stmt = $conn->prepare("SELECT id, name FROM videos WHERE user_id = ? ORDER BY name ASC");
$stmt->bind_param('i', $userId);
$stmt->execute();
$result = $stmt->get_result();

if ($result === FALSE) {
    $response['error'] = 'SQL Error: ' . $conn->error;
    echo json_encode($response);
    exit;
}

if ($result->num_rows > 0) {
    while($row = $result->fetch_assoc()) {
        $response['videos'][] = $row;
    }
}

$response['success'] = true;

$conn->close();

echo json_encode($response);
?>