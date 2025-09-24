<?php
session_start();
require_once 'db.php';

header('Content-Type: application/json');

// Get sorting parameters
$sortBy = isset($_GET['sortBy']) ? $_GET['sortBy'] : 'name'; // Default to 'name'
$sortOrder = isset($_GET['sortOrder']) ? $_GET['sortOrder'] : 'ASC'; // Default to 'ASC'

// Whitelist allowed columns to prevent SQL injection
$allowedSortBy = ['id', 'name', 'file_size', 'created_at'];
if (!in_array($sortBy, $allowedSortBy)) {
    $sortBy = 'name'; // Fallback to default if invalid
}

// Whitelist allowed sort orders
$allowedSortOrder = ['ASC', 'DESC'];
if (!in_array(strtoupper($sortOrder), $allowedSortOrder)) {
    $sortOrder = 'ASC'; // Fallback to default if invalid
}

// Require authentication and user context
if (!isset($_SESSION['loggedin'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    $conn->close();
    exit;
}
$userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
if (!$userId) {
    echo json_encode(['success' => false, 'error' => 'User not identified in session']);
    $conn->close();
    exit;
}

// Construct the SQL query with dynamic sorting
$sql = "SELECT id, name, file_size, video_path, created_at FROM videos WHERE user_id = ? ORDER BY " . $sortBy . " " . $sortOrder;
$stmt = $conn->prepare($sql);
if ($stmt === false) {
    echo json_encode(['success' => false, 'error' => 'Prepare failed: ' . $conn->error]);
    $conn->close();
    exit;
}
$stmt->bind_param('i', $userId);
$stmt->execute();
$result = $stmt->get_result();

$videos = [];
if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $videos[] = $row;
    }
}
$stmt->close();

echo json_encode($videos);

$conn->close();