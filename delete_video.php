<?php
session_start();

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if user is logged in
if (!isset($_SESSION['loggedin']) || (!isset($_SESSION['id']) && !isset($_SESSION['user_id']))) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

// Get the JSON input
$input = json_decode(file_get_contents('php://input'), true);

// Log the input for debugging
error_log("Delete video request: " . json_encode($input));

if (!isset($input['video_id']) || empty($input['video_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Video ID is required']);
    exit;
}

$videoId = $input['video_id'];
$userId = isset($_SESSION['id']) ? (int)$_SESSION['id'] : (int)$_SESSION['user_id'];

error_log("Attempting to delete video ID: $videoId for user ID: $userId");

try {
    // Use shared DB connection
    $conn = require 'db.php';
    
    if ($conn->connect_error) {
        throw new Exception("Connection failed: " . $conn->connect_error);
    }
    
    // First, get the video file path to delete the physical file
    $stmt = $conn->prepare("SELECT video_path, name FROM videos WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $videoId, $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $video = $result->fetch_assoc();
    
    error_log("Video found: " . json_encode($video));
    
    if (!$video) {
        error_log("Video not found for ID: $videoId");
        echo json_encode(['success' => false, 'message' => 'Video not found']);
        exit;
    }
    
    // Delete the physical video file if it exists
    if ($video['video_path']) {
        $uploadDir = __DIR__ . '/uploads_secure/';
        $fullPath = $uploadDir . $video['video_path'];
        
        if (file_exists($fullPath)) {
            error_log("Deleting physical file: " . $fullPath);
            if (unlink($fullPath)) {
                error_log("Physical file deleted successfully");
            } else {
                error_log("Failed to delete physical file: " . $fullPath);
            }
        } else {
            error_log("Physical file doesn't exist: " . $fullPath);
        }
        
        // Also clean up any old files with the same video_id pattern
        $oldFiles = glob($uploadDir . 'video_' . $videoId . '_*');
        foreach ($oldFiles as $oldFile) {
            if (file_exists($oldFile)) {
                error_log("Cleaning up old file: " . $oldFile);
                unlink($oldFile);
            }
        }
    } else {
        error_log("No video_path to delete for video ID: $videoId");
    }
    
    // Count related records before deletion for reporting (scoped by this video id)
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM video_details WHERE video_id = ?");
    $stmt->bind_param("i", $videoId);
    $stmt->execute();
    $result = $stmt->get_result();
    $detailsCount = $result->fetch_assoc()['count'];
    
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM possible_improvements WHERE video_id = ?");
    $stmt->bind_param("i", $videoId);
    $stmt->execute();
    $result = $stmt->get_result();
    $improvementsCount = $result->fetch_assoc()['count'];
    
    error_log("Found $detailsCount video details and $improvementsCount possible improvements for video ID: $videoId");
    
    // Delete the video record - only if owned by the user
    $stmt = $conn->prepare("DELETE FROM videos WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $videoId, $userId);
    $stmt->execute();
    $videoDeleted = $stmt->affected_rows;
    error_log("Deleted $videoDeleted video record for video ID: $videoId");
    
    if ($videoDeleted > 0) {
        error_log("Video deletion successful - related data preserved with video_id set to NULL");
        echo json_encode([
            'success' => true, 
            'message' => 'Video deleted successfully. Related data has been preserved.',
            'details' => [
                'video_deleted' => $videoDeleted,
                'video_details_preserved' => $detailsCount,
                'possible_improvements_preserved' => $improvementsCount
            ]
        ]);
    } else {
        error_log("No video record was deleted");
        echo json_encode(['success' => false, 'message' => 'Video not found or already deleted']);
    }
    
    $conn->close();
    
} catch (Exception $e) {
    error_log("Error in delete_video.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An error occurred while deleting the video: ' . $e->getMessage()]);
}
?>
