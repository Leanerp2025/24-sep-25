<?php
session_start();
header('Content-Type: application/json');

try {
    if (!isset($_SESSION['loggedin'])) {
        echo json_encode(['success' => false, 'error' => 'Not authenticated']);
        exit;
    }

    $conn = require __DIR__ . '/db.php';
    if (!$conn) {
        echo json_encode(['success' => false, 'error' => 'Database connection failed']);
        exit;
    }

    $inputRaw = file_get_contents('php://input');
    $input = json_decode($inputRaw, true);
    if (!is_array($input)) {
        $input = $_POST ?: [];
    }

    $videoId = isset($input['video_id']) ? (int)$input['video_id'] : null;
    $savedPath = isset($input['saved_path']) ? basename((string)$input['saved_path']) : null;
    $savedSize = isset($input['saved_size']) && is_numeric($input['saved_size']) ? (int)$input['saved_size'] : null;

    if (!$videoId || !$savedPath) {
        echo json_encode(['success' => false, 'error' => 'Missing video_id or saved_path']);
        exit;
    }

    // Validate the file exists inside uploads_secure
    $uploadsDir = __DIR__ . '/uploads_secure/';
    $fullPath = $uploadsDir . $savedPath;
    if (!file_exists($fullPath)) {
        echo json_encode(['success' => false, 'error' => 'Saved file not found on server']);
        exit;
    }

    if ($savedSize === null) {
        $savedSize = (int)@filesize($fullPath);
    }

    $stmt = $conn->prepare('UPDATE videos SET video_path = ?, file_size = ? WHERE id = ?');
    if (!$stmt) {
        echo json_encode(['success' => false, 'error' => 'Prepare failed: ' . $conn->error]);
        exit;
    }
    $stmt->bind_param('sii', $savedPath, $savedSize, $videoId);
    $ok = $stmt->execute();
    $stmt->close();

    if (!$ok) {
        echo json_encode(['success' => false, 'error' => 'Update failed']);
        exit;
    }

    echo json_encode(['success' => true, 'message' => 'Video path updated', 'saved_path' => $savedPath, 'saved_size' => $savedSize]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
