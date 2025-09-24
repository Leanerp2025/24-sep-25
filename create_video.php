<?php
session_start();
header('Content-Type: application/json');

// Security check
if (!isset($_SESSION['loggedin']) || !isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'User not logged in.']);
    exit;
}

$userId = $_SESSION['user_id'];

// Get database connection
$conn = require 'db.php';
if (!$conn) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed.']);
    exit;
}

// Parse the request data
$data = json_decode(file_get_contents('php://input'), true);
$name = isset($data['name']) ? trim($data['name']) : 'New Video';

// Create new video record with user_id
$stmt = $conn->prepare("INSERT INTO videos (name, user_id, created_at) VALUES (?, ?, NOW())");
if (!$stmt) {
    echo json_encode(['success' => false, 'error' => 'Failed to prepare statement.']);
    exit;
}

$stmt->bind_param("si", $name, $userId);

if (!$stmt->execute()) {
    echo json_encode(['success' => false, 'error' => 'Failed to create video record: ' . $stmt->error]);
    $stmt->close();
    $conn->close();
    exit;
}

$newVideoId = $stmt->insert_id;
$stmt->close();
$conn->close();

echo json_encode([
    'success' => true,
    'video_id' => $newVideoId,
    'name' => $name,
    'message' => 'New video created successfully'
]);
?>

