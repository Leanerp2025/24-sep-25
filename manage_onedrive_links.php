<?php
session_start();
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
header('Content-Type: application/json; charset=utf-8');
require_once 'db.php';

function respond($payload) {
    while (ob_get_level()) { ob_end_clean(); }
    $json = json_encode($payload);
    if ($json === false) { $json = '{"success":false,"error":"JSON encoding failed"}'; }
    echo $json;
    exit;
}

// Accept either 'user_id' or 'id' as session user key
if (!isset($_SESSION['loggedin']) || (!isset($_SESSION['user_id']) && !isset($_SESSION['id']))) {
    respond(['success' => false, 'error' => 'Not authenticated']);
}

// Normalize user id
$userId = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : intval($_SESSION['id']);

// Ensure DB connection is available
if (!$conn) {
    respond(['success' => false, 'error' => 'Database connection failed']);
}

// Ensure table exists with required schema
try {
    $conn->query("CREATE TABLE IF NOT EXISTS onedrive_links (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        video_id INT UNSIGNED NULL,
        onedrive_url TEXT NOT NULL,
        embed_code TEXT NULL,
        video_name VARCHAR(255) NULL,
        temp_path TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_video_id (video_id),
        CONSTRAINT fk_onedrive_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_onedrive_video FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Ensure temp_path exists if table predated the column
    $chkTemp = $conn->query("SHOW COLUMNS FROM onedrive_links LIKE 'temp_path'");
    if (!$chkTemp || $chkTemp->num_rows === 0) {
        @$conn->query("ALTER TABLE onedrive_links ADD COLUMN temp_path TEXT NULL AFTER video_name");
    }
} catch (Exception $e) { /* ignore */ }

$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? null;

try {
    switch ($action) {
        case 'save':
            $videoId = isset($input['video_id']) && is_numeric($input['video_id']) ? intval($input['video_id']) : null;
            $oneDriveUrl = $input['onedrive_url'] ?? null;
            $embedCode = $input['embed_code'] ?? null;
            $videoName = $input['video_name'] ?? null;
            $tempPath = $input['temp_path'] ?? null;
            
            if (!$oneDriveUrl) {
                echo json_encode(['success' => false, 'error' => 'OneDrive URL is required']);
                exit;
            }
            
            // Optional: trim video name to column length
            if ($videoName !== null) {
                $videoName = mb_substr($videoName, 0, 255);
            }

            // Check if this URL already exists for this user
            $checkStmt = $conn->prepare("SELECT id FROM onedrive_links WHERE user_id = ? AND onedrive_url = ?");
            $checkStmt->bind_param("is", $userId, $oneDriveUrl);
            $checkStmt->execute();
            $result = $checkStmt->get_result();
            
            if ($result->num_rows > 0) {
                // Update existing record
                $updateStmt = $conn->prepare("UPDATE onedrive_links SET video_id = ?, embed_code = ?, video_name = ?, temp_path = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND onedrive_url = ?");
                $updateStmt->bind_param("isssis", $videoId, $embedCode, $videoName, $tempPath, $userId, $oneDriveUrl);
                $updateStmt->execute();
                echo json_encode(['success' => true, 'message' => 'OneDrive link updated successfully']);
            } else {
                // Insert new record
                $insertStmt = $conn->prepare("INSERT INTO onedrive_links (user_id, video_id, onedrive_url, embed_code, video_name, temp_path) VALUES (?, ?, ?, ?, ?, ?)");
                $insertStmt->bind_param("iissss", $userId, $videoId, $oneDriveUrl, $embedCode, $videoName, $tempPath);
                $insertStmt->execute();
                echo json_encode(['success' => true, 'message' => 'OneDrive link saved successfully']);
            }
            break;
            
        case 'get_all':
            $stmt = $conn->prepare("SELECT id, video_id, onedrive_url, embed_code, video_name, temp_path, created_at FROM onedrive_links WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $links = [];
            while ($row = $result->fetch_assoc()) {
                $links[] = $row;
            }
            
            echo json_encode(['success' => true, 'links' => $links]);
            break;
            
        case 'get_by_video_id':
            $videoId = isset($input['video_id']) && is_numeric($input['video_id']) ? intval($input['video_id']) : null;
            if (!$videoId) {
                respond(['success' => false, 'error' => 'Video ID is required']);
            }
            
            $stmt = $conn->prepare("SELECT id, video_id, onedrive_url, embed_code, video_name, temp_path, created_at FROM onedrive_links WHERE user_id = ? AND video_id = ? ORDER BY created_at DESC LIMIT 1");
            $stmt->bind_param("ii", $userId, $videoId);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($row = $result->fetch_assoc()) {
                respond(['success' => true, 'link' => $row]);
            } else {
                respond(['success' => false, 'error' => 'No OneDrive link found for this video']);
            }
            break;
            
        case 'delete':
            $linkId = $input['link_id'] ?? null;
            if (!$linkId) {
                respond(['success' => false, 'error' => 'Link ID is required']);
            }
            
            $deleteStmt = $conn->prepare("DELETE FROM onedrive_links WHERE id = ? AND user_id = ?");
            $deleteStmt->bind_param("ii", $linkId, $userId);
            $deleteStmt->execute();
            
            if ($deleteStmt->affected_rows > 0) {
                respond(['success' => true, 'message' => 'OneDrive link deleted successfully']);
            } else {
                respond(['success' => false, 'error' => 'Link not found or not authorized']);
            }
            break;
            
        default:
            respond(['success' => false, 'error' => 'Invalid action']);
            break;
    }
    
} catch (Exception $e) {
    respond(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}

if ($conn) {
    $conn->close();
}
?>
