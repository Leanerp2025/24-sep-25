<?php
session_start();

// --- START: User Video Files Cleanup ---
if (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    error_log("logout.php: Starting cleanup for user ID: {$userId}");
    
    // Include the cleanup function
    require_once 'cleanup_user_videos.php';
    
    // Clean up all video files for this user
    $cleanupResult = cleanupUserVideos($userId);
    
    if ($cleanupResult['success']) {
        error_log("logout.php: Successfully cleaned up {$cleanupResult['deleted_files']} files and updated {$cleanupResult['updated_records']} records for user {$userId}");
        if (!empty($cleanupResult['errors'])) {
            error_log("logout.php: Cleanup errors: " . implode(', ', $cleanupResult['errors']));
        }
    } else {
        error_log("logout.php: Cleanup failed for user {$userId}: " . $cleanupResult['error']);
    }
}
// --- END: User Video Files Cleanup ---

// --- START: Temporary Video Cleanup ---
// Load path helpers for Desktop temp handling
$paths = __DIR__ . '/paths.php';
if (file_exists($paths)) {
    require_once $paths;
}

// Check if temporary video paths are stored in the session
if (isset($_SESSION['temp_video_path'])) {
    $tempDir = $_SESSION['temp_video_path'];
    error_log("logout.php: Cleaning up session temp directory: {$tempDir}");
    
    // Basic path validation to prevent deleting wrong directories
    if (function_exists('vc_get_desktop_temp_base') && function_exists('vc_is_path_in_dir') && function_exists('vc_delete_dir_recursive')) {
        $base = vc_get_desktop_temp_base();
        if ($base && vc_is_path_in_dir($tempDir, $base)) {
            vc_delete_dir_recursive($tempDir);
            error_log("logout.php: Deleted temp directory using vc_delete_dir_recursive: {$tempDir}");
        }
    } else {
        // Fallback: only delete if inside project temp/
        $projectTemp = realpath(__DIR__ . '/temp');
        $tempDirReal = realpath($tempDir);
        if ($projectTemp && $tempDirReal && strpos($tempDirReal, rtrim($projectTemp, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0) {
            $files = glob(rtrim($tempDirReal, "\\/") . DIRECTORY_SEPARATOR . '*', GLOB_MARK) ?: [];
            foreach ($files as $file) {
                if (is_dir($file)) {
                    @rmdir($file);
                } else {
                    @unlink($file);
                }
            }
            @rmdir($tempDirReal);
            error_log("logout.php: Deleted temp directory using fallback method: {$tempDir}");
        }
    }
}

// Clean up individual temp video paths
if (isset($_SESSION['temp_video_paths']) && is_array($_SESSION['temp_video_paths'])) {
    foreach ($_SESSION['temp_video_paths'] as $tempPath) {
        if (file_exists($tempPath)) {
            if (unlink($tempPath)) {
                error_log("logout.php: Deleted temp video file: {$tempPath}");
            } else {
                error_log("logout.php: Failed to delete temp video file: {$tempPath}");
            }
        }
    }
}
// --- END: Temporary Video Cleanup ---

// --- START: OneDrive temp links cleanup ---
if (isset($_SESSION['user_id'])) {
    $userId = (int)$_SESSION['user_id'];
    require_once __DIR__ . '/db.php';
    if ($conn) {
        // Fetch temp paths
        if ($stmt = $conn->prepare("SELECT temp_path FROM onedrive_links WHERE user_id = ? AND temp_path IS NOT NULL AND temp_path <> ''")) {
            $stmt->bind_param('i', $userId);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $p = $row['temp_path'];
                    if ($p) {
                        // Only delete regular files
                        if (@is_file($p) && @is_readable($p)) {
                            if (@unlink($p)) {
                                error_log("logout.php: Deleted OneDrive temp file from onedrive_links: {$p}");
                            } else {
                                error_log("logout.php: Failed to delete OneDrive temp file: {$p}");
                            }
                        }
                    }
                }
            }
            $stmt->close();
        }
        // Clear temp_path values
        if ($upd = $conn->prepare("UPDATE onedrive_links SET temp_path = NULL WHERE user_id = ?")) {
            $upd->bind_param('i', $userId);
            $upd->execute();
            $upd->close();
        }
        $conn->close();
    }
}
// --- END: OneDrive temp links cleanup ---

// --- START: Delete entire project temp/ folder ---
try {
    $projectTempRoot = __DIR__ . DIRECTORY_SEPARATOR . 'temp';
    if (is_dir($projectTempRoot)) {
        $realTemp = realpath($projectTempRoot);
        $projectRoot = realpath(__DIR__);
        // Safety: ensure temp folder is inside project directory
        if ($realTemp && $projectRoot && strpos($realTemp, rtrim($projectRoot, DIRECTORY_SEPARATOR)) === 0) {
            // Recursively delete contents
            $it = new RecursiveDirectoryIterator($realTemp, FilesystemIterator::SKIP_DOTS);
            $ri = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($ri as $path) {
                $p = $path->getPathname();
                if ($path->isDir()) {
                    @rmdir($p);
                } else {
                    @unlink($p);
                }
            }
            // Remove temp directory itself and recreate
            @rmdir($realTemp);
            @mkdir($realTemp, 0775, true);
            error_log("logout.php: Deleted and recreated entire temp/ folder");
        } else {
            error_log("logout.php: Temp folder safety check failed; skipping full temp deletion");
        }
    }
} catch (Throwable $t) {
    error_log('logout.php: Error deleting temp folder: ' . $t->getMessage());
}
// --- END: Delete entire project temp/ folder ---

error_log("logout.php: Destroying session and redirecting to index.php");
session_destroy();
header('Location: index.php');
exit;
?>