<?php
session_start();
require_once 'db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['loggedin'])) {
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}

$userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
if (!$userId) {
    echo json_encode(['success' => false, 'error' => 'User not identified in session']);
    exit;
}

$stmt = $conn->prepare("SELECT id, name FROM videos WHERE user_id = ? AND name != 'V2' AND name != 'V3' ORDER BY id ASC");
if ($stmt === false) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $conn->error]);
    exit;
}
$stmt->bind_param('i', $userId);
$stmt->execute();
$result = $stmt->get_result();

$videos = [];
while ($row = $result->fetch_assoc()) {
    $videos[] = $row;
}
$stmt->close();

echo json_encode(['success' => true, 'data' => $videos]);
$conn->close();
?>