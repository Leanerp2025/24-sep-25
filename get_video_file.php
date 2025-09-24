<?php
session_start();
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
// Ensure compression is off for accurate Content-Length and clean streaming
ini_set('zlib.output_compression', '0');
// Avoid timeouts while streaming large files
@set_time_limit(0);

// Require authentication
if (!isset($_SESSION['loggedin'])) {
    http_response_code(401);
    exit('Unauthorized');
}

$video_id = $_GET['video_id'] ?? null;
error_log('get_video_file.php: video_id = ' . $video_id);

if (!$video_id) {
    error_log('get_video_file.php: video_id is required');
    http_response_code(400);
    exit('Bad Request: video_id is required');
}

// Build absolute path
$uploadDir = __DIR__ . '/uploads_secure/';
$videoFile = null;

// Try to get video info from database if possible, restricted to current user
try {
    if (isset($_SESSION['loggedin'])) {
        $conn = require 'db.php';
        $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
        // Get video information including the video_path; ensure ownership
        $stmt = $conn->prepare("SELECT name, file_size, video_path FROM videos WHERE id = ? AND user_id = ?");
        $stmt->bind_param("ii", $video_id, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $video = $result->fetch_assoc();
        $stmt->close();
        $conn->close();
        if (!$video) {
            http_response_code(403);
            exit('Forbidden');
        }

        if ($video && !empty($video['video_path'])) {
            error_log("get_video_file.php: DB video_path found: '{$video['video_path']}'");
            
            if (strpos($video['video_path'], 'http') === 0) {
                // This is a OneDrive URL, redirect to it
                error_log("get_video_file.php: OneDrive URL detected, redirecting");
                
                $oneDriveUrl = $video['video_path'];
                
                // Convert SharePoint/Stream link to direct download URL
                if (strpos($oneDriveUrl, 'stream.aspx') !== false || strpos($oneDriveUrl, 'sharepoint.com') !== false) {
                    $urlParts = parse_url($oneDriveUrl);
                    parse_str($urlParts['query'] ?? '', $queryParams);
                    
                    if (isset($queryParams['id'])) {
                        // Decode the id parameter which is URL encoded
                        $decodedId = urldecode($queryParams['id']);
                        error_log("get_video_file.php: SharePoint id parameter: " . $decodedId);
                        
                        // Build the direct download URL for SharePoint
                        $directUrl = $urlParts['scheme'] . '://' . $urlParts['host'] . '/_layouts/15/download.aspx?SourceUrl=' . urlencode($decodedId);
                        error_log("get_video_file.php: Redirecting to SharePoint download URL: " . $directUrl);
                        
                        header('Location: ' . $directUrl);
                        exit;
                    }
                } else if (strpos($oneDriveUrl, '1drv.ms') !== false || strpos($oneDriveUrl, 'onedrive') !== false) {
                    // Regular OneDrive link
                    $directUrl = $oneDriveUrl . (strpos($oneDriveUrl, '?') ? '&download=1' : '?download=1');
                    error_log("get_video_file.php: Redirecting to OneDrive download URL: " . $directUrl);
                    header('Location: ' . $directUrl);
                    exit;
                }
                
                // Fallback: redirect to original URL
                error_log("get_video_file.php: Using fallback redirect to: " . $oneDriveUrl);
                header('Location: ' . $oneDriveUrl);
                exit;
            } else {
                // This is a local file path
                $candidate = $uploadDir . $video['video_path'];
                error_log("get_video_file.php: Local file path. Checking candidate path: '$candidate'");
                if (file_exists($candidate)) {
                    $videoFile = $candidate;
                    error_log("get_video_file.php: Candidate path exists. Using file: $videoFile");
                } else {
                    error_log("get_video_file.php: Candidate path does NOT exist.");
                }
            }
        }
    }
} catch (Exception $e) {
    error_log("get_video_file.php: Database error, falling back to glob: " . $e->getMessage());
}

// Fallback to saved OneDrive temp_path or glob pattern if DB path missing, invalid, or DB unavailable
if ($videoFile === null) {
    error_log("get_video_file.php: videoFile is null, attempting OneDrive temp_path and glob fallbacks.");

    // 1) Try saved temp_path from onedrive_links
    try {
        $conn2 = require 'db.php';
        $userId = null;
        if (isset($_SESSION['id'])) { $userId = (int)$_SESSION['id']; }
        elseif (isset($_SESSION['user_id'])) { $userId = (int)$_SESSION['user_id']; }

        if ($conn2) {
            if ($userId) {
                $stmt2 = $conn2->prepare("SELECT temp_path FROM onedrive_links WHERE user_id = ? AND video_id = ? ORDER BY updated_at DESC, created_at DESC LIMIT 1");
                $stmt2->bind_param("ii", $userId, $video_id);
            } else {
                // Without user context, do not allow fallback access
                http_response_code(403);
                exit('Forbidden');
            }
            if ($stmt2 && $stmt2->execute()) {
                $res2 = $stmt2->get_result();
                if ($row2 = $res2->fetch_assoc()) {
                    $tempPath = $row2['temp_path'] ?? null;
                    if ($tempPath && file_exists($tempPath)) {
                        $videoFile = $tempPath;
                        error_log("get_video_file.php: Using temp_path from DB: $videoFile");
                    } else {
                        error_log("get_video_file.php: temp_path from DB missing or not found on disk");
                    }
                }
            }
            if ($stmt2) { $stmt2->close(); }
            $conn2->close();
        }
    } catch (Exception $e) {
        error_log('get_video_file.php: Error checking onedrive_links: ' . $e->getMessage());
    }

    // 2) If still not found, look in uploads_secure by pattern
    if ($videoFile === null) {
        $glob_pattern = $uploadDir . 'video_' . intval($video_id) . '_*';
        error_log("get_video_file.php: Glob pattern: '$glob_pattern'");
        $matches = glob($glob_pattern);
        if (!empty($matches)) {
            error_log("get_video_file.php: Glob found matches: " . print_r($matches, true));
            // Choose the most recent file by modification time
            usort($matches, function($a, $b) { return filemtime($b) - filemtime($a); });
            $videoFile = $matches[0];
            error_log("get_video_file.php: Using glob fallback file: $videoFile");
        }
    }

    // 3) If still not found, search temp dirs for any session
    if ($videoFile === null) {
        error_log("get_video_file.php: No upload match; searching temp dirs...");
        $tempRoot = __DIR__ . '/temp/';
        $tempCandidates = glob($tempRoot . '*/video_' . intval($video_id) . '_*');
        if (!empty($tempCandidates)) {
            usort($tempCandidates, function($a, $b) { return filemtime($b) - filemtime($a); });
            $candidateTempFile = $tempCandidates[0];
            error_log("get_video_file.php: Found temp candidate: $candidateTempFile");
            $videoFile = $candidateTempFile;
        } else {
            error_log("get_video_file.php: No temp candidates found.");
        }
    }
}

if ($videoFile === null) {
    error_log('get_video_file.php: No video file found for video_id ' . $video_id);
    http_response_code(404);
    exit('Video file not found on disk');
}

// Check if file exists and is readable
if (!file_exists($videoFile) || !is_readable($videoFile)) {
    error_log('get_video_file.php: Video file not accessible: ' . $videoFile);
    http_response_code(404);
    exit('Video file not accessible');
}

// Get file info
$fileInfo = pathinfo($videoFile);
$fileSize = filesize($videoFile);
$extension = strtolower($fileInfo['extension'] ?? '');

// Determine MIME type based on file extension
$mimeType = 'video/mp4'; // Default fallback
switch ($extension) {
    case 'mp4':
        $mimeType = 'video/mp4';
        break;
    case 'webm':
        $mimeType = 'video/webm';
        break;
    case 'ogg':
    case 'ogv':
        $mimeType = 'video/ogg';
        break;
    case 'avi':
        $mimeType = 'video/x-msvideo';
        break;
    case 'mov':
        $mimeType = 'video/quicktime';
        break;
    case 'wmv':
        $mimeType = 'video/x-ms-wmv';
        break;
    case 'flv':
        $mimeType = 'video/x-flv';
        break;
    case 'mkv':
        $mimeType = 'video/x-matroska';
        break;
    case '3gp':
        $mimeType = 'video/3gpp';
        break;
    case 'm4v':
        $mimeType = 'video/x-m4v';
        break;
    default:
        // Try to detect MIME type using PHP function
        if (function_exists('mime_content_type')) {
            $detectedMime = mime_content_type($videoFile);
            if ($detectedMime && strpos($detectedMime, 'video/') === 0) {
                $mimeType = $detectedMime;
            }
        }
        // If still no valid video MIME type, try finfo
        if ($mimeType === 'video/mp4' && function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $detectedMime = finfo_file($finfo, $videoFile);
            finfo_close($finfo);
            if ($detectedMime && strpos($detectedMime, 'video/') === 0) {
                $mimeType = $detectedMime;
            }
        }
        // If no MIME detection available, default to MP4 for unknown extensions
        break;
}

error_log("get_video_file.php: File extension: $extension, MIME type: $mimeType");

// Prepare headers common to both full and partial content
header('Content-Type: ' . $mimeType);
header('Accept-Ranges: bytes');
header('Cache-Control: no-cache');

// Clean any buffered output before streaming bytes
while (ob_get_level()) { ob_end_clean(); }

// Check if this is a range request (for seeking in video)
$rangeHeader = isset($_SERVER['HTTP_RANGE']) ? $_SERVER['HTTP_RANGE'] : null;
if ($rangeHeader && preg_match('/bytes=([0-9]*)-([0-9]*)/', $rangeHeader, $matches)) {
    $start = ($matches[1] !== '') ? (int)$matches[1] : 0;
    $end = ($matches[2] !== '') ? (int)$matches[2] : ($fileSize - 1);
    if ($end >= $fileSize) { $end = $fileSize - 1; }
    if ($start > $end) { $start = 0; }

    header('HTTP/1.1 206 Partial Content');
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
    header('Content-Length: ' . ($end - $start + 1));

    $handle = fopen($videoFile, 'rb');
    if ($handle !== false) {
        fseek($handle, $start);
        $buffer = 1024 * 1024; // 1MB chunks
        $bytesToOutput = $end - $start + 1;
        while ($bytesToOutput > 0 && !feof($handle)) {
            $readSize = ($bytesToOutput > $buffer) ? $buffer : $bytesToOutput;
            $data = fread($handle, $readSize);
            if ($data === false) { break; }
            echo $data;
            flush();
            $bytesToOutput -= strlen($data);
        }
        fclose($handle);
    }
    exit;
}

// Full content response
header('Content-Length: ' . $fileSize);
readfile($videoFile);
exit;
?>
