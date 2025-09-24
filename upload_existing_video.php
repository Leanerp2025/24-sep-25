<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
header('Content-Type: application/json');
// Improve upload reliability
ini_set('zlib.output_compression', '0');
@set_time_limit(0);
ini_set('max_execution_time', 0);
ini_set('max_input_time', -1);

$conn = require 'db.php';

// Require authentication
if (!isset($_SESSION['loggedin'])) {
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;

$response = ['success' => false, 'error' => ''];

$video_id = (isset($_POST['video_id']) && $_POST['video_id'] !== '') ? $_POST['video_id'] : null;
$video_id_provided = $video_id !== null;

// --- ADDED LOGGING ---
error_log("upload_existing_video.php: Received video_id = " . var_export($video_id, true));
// --- END ADDED LOGGING ---

// Prepare paths and keep existing data. Do NOT delete old video until new upload succeeds.

// 1. Get current video name (for response convenience) if ID was provided
$video_name_from_db = null;
if ($video_id_provided) {
    $stmt_get_old = $conn->prepare("SELECT name FROM videos WHERE id = ? AND user_id = ?");
    $stmt_get_old->bind_param("ii", $video_id, $userId);
    $stmt_get_old->execute();
    $result_old = $stmt_get_old->get_result();
    if ($row_old = $result_old->fetch_assoc()) {
        $video_name_from_db = $row_old['name'];
    }
    $stmt_get_old->close();
    if ($video_name_from_db === null) {
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Video not found or not authorized']);
        exit;
    }
}

$uploadDir = __DIR__ . '/uploads_secure/';

// Handle new video file upload
if (!isset($_FILES['video']) || $_FILES['video']['error'] !== UPLOAD_ERR_OK) {
    $error_message = 'Video file upload failed.';
    if (isset($_FILES['video'])) {
        $error_message .= ' Error code: ' . $_FILES['video']['error'];
        error_log('$_FILES[\'video\'] content: ' . print_r($_FILES['video'], true));
    } else {
        $error_message .= ' $_FILES[\'video\'] not set.';
    }
    $response['error'] = $error_message;
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

// Ensure the upload directory exists and is writable
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true); // Create directory if it doesn't exist
}
if (!is_writable($uploadDir)) {
    $response['error'] = 'Upload directory is not writable: ' . $uploadDir;
    error_log('Upload directory not writable: ' . $uploadDir);
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode($response);
    exit;
}

// If no video_id was provided, create a new video record first to obtain an ID
if (!$video_id) {
    $originalName = isset($_FILES['video']['name']) ? basename($_FILES['video']['name']) : 'Uploaded Video';
    if ($userId) {
        $stmt_new = $conn->prepare("INSERT INTO videos (name, user_id) VALUES (?, ?)");
    } else {
        $stmt_new = $conn->prepare("INSERT INTO videos (name) VALUES (?)");
    }
    if ($stmt_new === false) {
        $response['error'] = 'Database prepare error (create video): ' . $conn->error;
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($response);
        exit;
    }
    if ($userId) { $stmt_new->bind_param("si", $originalName, $userId); }
    else { $stmt_new->bind_param("s", $originalName); }
    if (!$stmt_new->execute()) {
        $response['error'] = 'Database execute error (create video): ' . $stmt_new->error;
        $stmt_new->close();
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($response);
        exit;
    }
    $video_id = $conn->insert_id;
    $video_name_from_db = $originalName;
    $stmt_new->close();
}

$fileName = 'video_' . $video_id . '_' . uniqid() . '_' . basename($_FILES['video']['name']);
$fileSize = isset($_FILES['video']['size']) ? (int)$_FILES['video']['size'] : null;
$uploadFile = $uploadDir . $fileName;

error_log('Attempting to move uploaded file from: ' . $_FILES['video']['tmp_name'] . ' to: ' . $uploadFile);

if (move_uploaded_file($_FILES['video']['tmp_name'], $uploadFile)) {
    error_log('File moved successfully.');
    // Verify file size to ensure complete upload
    $reportedSize = isset($_FILES['video']['size']) ? (int)$_FILES['video']['size'] : null;
    $actualSize = @filesize($uploadFile);
    if ($reportedSize !== null && $actualSize !== false && $actualSize !== $reportedSize) {
        error_log("Size mismatch after move: reported={$reportedSize}, actual={$actualSize}. Deleting file.");
        @unlink($uploadFile);
        $response['error'] = 'Upload incomplete: received ' . $actualSize . ' of ' . $reportedSize . ' bytes. Please try again.';
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($response);
        exit;
    }
    // First update DB to point to new file
    $finalSize = ($actualSize !== false && $actualSize !== null) ? (int)$actualSize : (int)$fileSize;
    if ($userId) {
        $stmt = $conn->prepare("UPDATE videos SET file_size = ?, video_path = ? WHERE id = ? AND user_id = ?");
        $stmt->bind_param("isii", $finalSize, $fileName, $video_id, $userId);
    } else {
        $stmt = $conn->prepare("UPDATE videos SET file_size = ?, video_path = ? WHERE id = ?");
        $stmt->bind_param("isi", $finalSize, $fileName, $video_id);
    }

    if ($stmt->execute()) {
        error_log('Database updated successfully for video_id = ' . $video_id);

        // After DB update succeeds, delete any old files matching the old pattern to reclaim space
        $oldFiles = glob($uploadDir . 'video_' . $video_id . '_*');
        foreach ($oldFiles as $old) {
            // Keep the newly uploaded file; delete others
            if (basename($old) !== $fileName && file_exists($old)) {
                @unlink($old);
            }
        }

        // If this was a brand new video (no ID provided initially), auto-create a default details row
        if (!$video_id_provided) {
            // Ensure the video_details table exists (minimal schema)
            $tbl = @$conn->query("SHOW TABLES LIKE 'video_details'");
            if (!$tbl || $tbl->num_rows === 0) {
                @$conn->query("CREATE TABLE video_details (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    video_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NULL,
                    id_fe INT(6) UNSIGNED NULL,
                    operator VARCHAR(255) NULL,
                    description TEXT NULL,
                    va_nva_enva VARCHAR(10) NULL,
                    activity_type VARCHAR(30) NOT NULL DEFAULT 'manual',
                    start_time VARCHAR(50) NULL,
                    end_time VARCHAR(50) NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_vd_video_id (video_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            $stmt_chk = $conn->prepare("SELECT id FROM video_details WHERE video_id = ? LIMIT 1");
            if ($stmt_chk) {
                $stmt_chk->bind_param("i", $video_id);
                $stmt_chk->execute();
                $res_chk = $stmt_chk->get_result();
                $has_details = ($res_chk && $res_chk->num_rows > 0);
                $stmt_chk->close();

                if (!$has_details) {
                    // Create a minimal default row to populate the UI
                    $id_fe = 1; // start with 1
                    $activity_type = 'manual';
                    if ($userId) {
                        $stmt_ins = $conn->prepare("INSERT INTO video_details (video_id, user_id, id_fe, activity_type) VALUES (?, ?, ?, ?)");
                    } else {
                        $stmt_ins = $conn->prepare("INSERT INTO video_details (video_id, id_fe, activity_type) VALUES (?, ?, ?)");
                    }
                    if ($stmt_ins) {
                        if ($userId) { $stmt_ins->bind_param("iiis", $video_id, $userId, $id_fe, $activity_type); }
                        else { $stmt_ins->bind_param("iis", $video_id, $id_fe, $activity_type); }
                        @$stmt_ins->execute();
                        $stmt_ins->close();
                    }
                }
            }
        }

        // Return success
        $response['success'] = true;
        $response['message'] = 'Video uploaded successfully.';
        $response['video_name'] = $video_name_from_db;
        $response['video_id'] = $video_id;

    } else {
        error_log('Database update failed for video_id = ' . $video_id . ': ' . $stmt->error);
        // If DB update fails, try to delete the newly uploaded file
        if (file_exists($uploadFile)) {
            unlink($uploadFile);
        }
        $response['error'] = 'Database error: ' . $stmt->error;
    }
    $stmt->close();
} else {
    $last_error = error_get_last();
    $response['error'] = 'Failed to move uploaded file. PHP Error: ' . ($last_error['message'] ?? 'Unknown error');
    error_log('Failed to move uploaded file. PHP Error: ' . print_r($last_error, true));
}

$conn->close();

while (ob_get_level()) { ob_end_clean(); }
echo json_encode($response);
?>
