<?php
// Script to clean up all video files for a specific user
require_once 'db.php';

function cleanupUserVideos($userId) {
    global $conn;
    
    if (!$conn) {
        error_log("cleanup_user_videos: Database connection failed");
        return false;
    }
    
    try {
        // Get all video files for this user
        $stmt = $conn->prepare("SELECT id, name, video_path, file_size FROM videos WHERE user_id = ? AND (video_path IS NOT NULL OR file_size IS NOT NULL)");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $deletedFiles = 0;
        $errors = [];
        
        while ($video = $result->fetch_assoc()) {
            $videoId = $video['id'];
            $videoPath = $video['video_path'];
            
            error_log("cleanup_user_videos: Processing video ID {$videoId}, path: {$videoPath}");
            
            // Delete physical file if it exists and is a local file
            if ($videoPath && !filter_var($videoPath, FILTER_VALIDATE_URL)) {
                // It's a local file path
                $uploadDir = __DIR__ . '/uploads_secure/';
                $fullPath = $uploadDir . $videoPath;
                
                if (file_exists($fullPath)) {
                    if (unlink($fullPath)) {
                        error_log("cleanup_user_videos: Deleted file: {$fullPath}");
                        $deletedFiles++;
                    } else {
                        $errors[] = "Failed to delete file: {$fullPath}";
                        error_log("cleanup_user_videos: Failed to delete file: {$fullPath}");
                    }
                }
                
                // Clean up any old files with the same video_id pattern
                $oldFiles = glob($uploadDir . 'video_' . $videoId . '_*');
                foreach ($oldFiles as $oldFile) {
                    if (file_exists($oldFile)) {
                        if (unlink($oldFile)) {
                            error_log("cleanup_user_videos: Deleted old file: {$oldFile}");
                            $deletedFiles++;
                        } else {
                            $errors[] = "Failed to delete old file: {$oldFile}";
                        }
                    }
                }
            }
            
            // Also check temp directory for any temporary files
            $tempDir = __DIR__ . '/temp/';
            if (is_dir($tempDir)) {
                $tempFiles = glob($tempDir . '*video_' . $videoId . '*');
                foreach ($tempFiles as $tempFile) {
                    if (file_exists($tempFile)) {
                        if (unlink($tempFile)) {
                            error_log("cleanup_user_videos: Deleted temp file: {$tempFile}");
                            $deletedFiles++;
                        } else {
                            $errors[] = "Failed to delete temp file: {$tempFile}";
                        }
                    }
                }
            }
        }
        
        // Update database to clear file references for this user
        $updateStmt = $conn->prepare("UPDATE videos SET video_path = NULL, file_size = NULL WHERE user_id = ?");
        $updateStmt->bind_param("i", $userId);
        $updateResult = $updateStmt->execute();
        $updatedRows = $updateStmt->affected_rows;
        
        error_log("cleanup_user_videos: Updated {$updatedRows} video records for user {$userId}");
        
        if (!empty($errors)) {
            error_log("cleanup_user_videos: Errors occurred: " . implode(', ', $errors));
        }
        
        return [
            'success' => true,
            'deleted_files' => $deletedFiles,
            'updated_records' => $updatedRows,
            'errors' => $errors
        ];
        
    } catch (Exception $e) {
        error_log("cleanup_user_videos: Exception: " . $e->getMessage());
        return [
            'success' => false,
            'error' => $e->getMessage()
        ];
    }
}

// If called directly (for testing)
if (isset($_GET['user_id']) && isset($_GET['test'])) {
    session_start();
    
    // Only allow if user is logged in and cleaning their own files
    if (!isset($_SESSION['loggedin']) || !isset($_SESSION['user_id'])) {
        die('Not authenticated');
    }
    
    $userId = (int)$_GET['user_id'];
    if ($userId !== (int)$_SESSION['user_id']) {
        die('Not authorized to clean other user files');
    }
    
    header('Content-Type: application/json');
    echo json_encode(cleanupUserVideos($userId));
}
?>
