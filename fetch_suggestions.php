<?php
session_start();
$conn = require 'db.php';

$query = isset($_GET['query']) ? $_GET['query'] : '';
$suggestions = [];

if (strlen($query) > 0) {
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    $stmt = $conn->prepare("SELECT name FROM videos WHERE user_id = ? AND name LIKE ? LIMIT 10");
    $search_param = "%{$query}%";
    $stmt->bind_param("is", $userId, $search_param);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $suggestions[] = $row['name'];
    }
    $stmt->close();
}

$conn->close();

echo json_encode($suggestions);
?>