<?php
session_start();

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if user is logged in (accept either 'id' or 'user_id')
if (!isset($_SESSION['loggedin']) || (!isset($_SESSION['id']) && !isset($_SESSION['user_id']))) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

// Get the JSON input
$input = json_decode(file_get_contents('php://input'), true);

// Log the input for debugging
error_log("Delete video file request: " . json_encode($input));

if (!isset($input['video_id']) || empty($input['video_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Video ID is required']);
    exit;
}

$videoId = $input['video_id'];
// Normalize session user id
$userId = isset($_SESSION['id']) ? (int)$_SESSION['id'] : (int)$_SESSION['user_id'];

error_log("Attempting to delete video file for video ID: $videoId for user ID: $userId");

try {
    // Use shared DB connection
    $conn = require 'db.php';
    
    // First, get the video file path to delete the physical file
    $stmt = $conn->prepare("SELECT video_path, name, file_size FROM videos WHERE id = ? AND user_id = ?");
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
    
    $fileDeleted = false;
    $fileSize = $video['file_size'];
    
    // Delete the physical video file if it exists
    if ($video['video_path']) {
        $uploadDir = __DIR__ . '/uploads_secure/';
        $fullPath = $uploadDir . $video['video_path'];
        
        if (file_exists($fullPath)) {
            error_log("Deleting physical file: " . $fullPath);
            if (unlink($fullPath)) {
                error_log("Physical file deleted successfully");
                $fileDeleted = true;
            } else {
                error_log("Failed to delete physical file: " . $fullPath);
            }
        } else {
            error_log("Physical file doesn't exist: " . $fullPath);
            $fileDeleted = true; // Consider it deleted if it doesn't exist
        }
        
        // Also clean up any old files with the same video_id pattern
        $oldFiles = glob($uploadDir . 'video_' . $videoId . '_*');
        foreach ($oldFiles as $oldFile) {
            if (file_exists($oldFile)) {
                error_log("Cleaning up old file: " . $oldFile);
                unlink($oldFile);
                $fileDeleted = true;
            }
        }
    } else {
        error_log("No video_path to delete for video ID: $videoId");
        $fileDeleted = true; // No file to delete, consider it successful
    }
    
    // Additionally: Clean up any OneDrive link records and temporary files so the video does not "come back"
    try {
        // 1) Remove any temp files referenced in onedrive_links for this user/video
        $stmtLinks = $conn->prepare("SELECT id, temp_path FROM onedrive_links WHERE user_id = ? AND video_id = ?");
        if ($stmtLinks) {
            $stmtLinks->bind_param("ii", $userId, $videoId);
            if ($stmtLinks->execute()) {
                $resLinks = $stmtLinks->get_result();
                while ($rowL = $resLinks->fetch_assoc()) {
                    $tempPath = $rowL['temp_path'] ?? null;
                    if ($tempPath && is_string($tempPath)) {
                        // Best effort delete; ignore errors
                        if (file_exists($tempPath)) {
                            @unlink($tempPath);
                            error_log("Deleted OneDrive temp_path file: " . $tempPath);
                        } else {
                            error_log("OneDrive temp_path file not found: " . $tempPath);
                        }
                    }
                }
            }
            $stmtLinks->close();
        }

        // 2) Delete onedrive_links rows to break fallback association
        $stmtDelLinks = $conn->prepare("DELETE FROM onedrive_links WHERE user_id = ? AND video_id = ?");
        if ($stmtDelLinks) {
            $stmtDelLinks->bind_param("ii", $userId, $videoId);
            $stmtDelLinks->execute();
            error_log("Deleted onedrive_links rows for user_id=$userId, video_id=$videoId; affected_rows=" . $stmtDelLinks->affected_rows);
            $stmtDelLinks->close();
        }

        // 3) Also clear any temp files under the temp/ directory that match this video id pattern
        $tempRoot = __DIR__ . '/temp/';
        $tempPatterns = [
            $tempRoot . 'video_' . intval($videoId) . '_*',
            $tempRoot . '*/video_' . intval($videoId) . '_*', // nested session dirs
        ];
        foreach ($tempPatterns as $pat) {
            $matches = glob($pat);
            if (is_array($matches)) {
                foreach ($matches as $tmpFile) {
                    if (is_file($tmpFile)) {
                        @unlink($tmpFile);
                        error_log("Deleted temp file: " . $tmpFile);
                    }
                }
            }
        }
    } catch (Throwable $te) {
        // Do not fail overall deletion if cleanup fails; just log it
        error_log("Cleanup of OneDrive links/temp failed for video ID $videoId: " . $te->getMessage());
    }
    
    // Update the video record to remove file information but keep the video record
    $stmt = $conn->prepare("UPDATE videos SET video_path = NULL, file_size = NULL WHERE id = ? AND user_id = ? AND (video_path IS NOT NULL OR file_size IS NOT NULL)");
    $stmt->bind_param("ii", $videoId, $userId);
    $stmt->execute();
    $videoUpdated = $stmt->affected_rows;
    error_log("Updated $videoUpdated video record to remove file information for video ID: $videoId");
    
    // Check if video record exists for this user (even if no update was needed)
    $stmt = $conn->prepare("SELECT id FROM videos WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $videoId, $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $videoExists = $result->num_rows > 0;
    
    if ($videoExists) {
        if ($videoUpdated > 0) {
            error_log("Video file deletion successful - file removed, data preserved");
            echo json_encode([
                'success' => true, 
                'message' => 'Video file deleted successfully. Video details and improvements have been preserved.',
                'details' => [
                    'video_id' => $videoId,
                    'file_deleted' => $fileDeleted,
                    'file_size_removed' => $fileSize,
                    'video_record_updated' => $videoUpdated
                ]
            ]);
        } else {
            // Video exists but already has no file - this is still a success case
            error_log("Video already has no file - returning success");
            echo json_encode([
                'success' => true, 
                'message' => 'Video file already deleted. Video details and improvements have been preserved.',
                'details' => [
                    'video_id' => $videoId,
                    'file_deleted' => $fileDeleted,
                    'file_size_removed' => $fileSize,
                    'video_record_updated' => $videoUpdated,
                    'already_no_file' => true
                ]
            ]);
        }
    } else {
        error_log("Video record not found for ID: $videoId");
        echo json_encode(['success' => false, 'message' => 'Video not found']);
    }
    
    $conn->close();
    
} catch (Exception $e) {
    error_log("Error in delete_video_file.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An error occurred while deleting the video file: ' . $e->getMessage()]);
}
?>
