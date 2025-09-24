<?php
session_start();
require_once 'db.php';

error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['loggedin'])) {
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// Get JSON data
$input = json_decode(file_get_contents('php://input'), true);

// Log the received data for debugging
error_log("save_possible_improvement.php: Received input data: " . print_r($input, true));

if (!isset($input['improvements']) || !is_array($input['improvements'])) {
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => 'Invalid data format']);
    exit;
}

$success = true;
$errors = [];

try {
    // Ensure schema: add user_id column if missing
    try {
        $chk = $conn->query("SHOW COLUMNS FROM possible_improvements LIKE 'user_id'");
        if (!$chk || $chk->num_rows === 0) {
            @$conn->query("ALTER TABLE possible_improvements ADD COLUMN user_id INT UNSIGNED NULL AFTER id");
            @$conn->query("ALTER TABLE possible_improvements ADD INDEX idx_pi_user_id (user_id)");
            @$conn->query("ALTER TABLE possible_improvements ADD CONSTRAINT fk_pi_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL");
        }
    } catch (Exception $e) { /* ignore ensure errors */ }

    // Begin transaction
    $conn->begin_transaction();
    
    foreach ($input['improvements'] as $improvement) {
        $id = isset($improvement['id']) && $improvement['id'] !== 'null' && $improvement['id'] !== '' ? $improvement['id'] : null;
        $video_detail_id = $improvement['video_detail_id'] ?? '';
        $cycle_number = $improvement['cycle_number'] ?? '';
        $improvement_text = $improvement['improvement'] ?? '';
        $type_of_benefits = $improvement['type_of_benefits'] ?? '';
        $video_id = $improvement['video_id'] ?? null;
        
        // Log the received data for debugging
        error_log("save_possible_improvement.php: Processing improvement - id: $id, video_detail_id: $video_detail_id, cycle_number: $cycle_number, improvement: $improvement_text, type_of_benefits: $type_of_benefits");
        
        // Validate required fields
        if (empty($video_detail_id) || empty($cycle_number) || empty($improvement_text) || empty($type_of_benefits)) {
            $errors[] = 'Missing required fields';
            $success = false;
            continue;
        }
        if (empty($video_id)) {
            $errors[] = 'Missing video_id';
            $success = false;
            continue;
        }
        
        $user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : (isset($_SESSION['id']) ? intval($_SESSION['id']) : null);

        // Ownership checks
        if ($user_id !== null) {
            if ($id) {
                // Updating existing improvement: ensure it belongs to a video owned by the user
                $own = $conn->prepare("SELECT 1 FROM possible_improvements pi JOIN videos v ON v.id = pi.video_id WHERE pi.id = ? AND v.user_id = ? LIMIT 1");
                if (!$own) { $errors[] = 'Ownership check prepare failed'; $success = false; continue; }
                $own->bind_param('ii', $id, $user_id);
                $own->execute();
                $ownRes = $own->get_result();
                $own->close();
                if (!$ownRes || $ownRes->num_rows === 0) {
                    $errors[] = 'Not authorized to modify this improvement';
                    $success = false;
                    continue;
                }
            } else {
                // Inserting new improvement: ensure target video belongs to the user
                $own = $conn->prepare("SELECT 1 FROM videos WHERE id = ? AND user_id = ? LIMIT 1");
                if (!$own) { $errors[] = 'Ownership check prepare failed'; $success = false; continue; }
                $own->bind_param('ii', $video_id, $user_id);
                $own->execute();
                $ownRes = $own->get_result();
                $own->close();
                if (!$ownRes || $ownRes->num_rows === 0) {
                    $errors[] = 'Not authorized to add improvements to this video';
                    $success = false;
                    continue;
                }
            }
        }

        if ($id) {
            // Update existing record
            if ($user_id !== null) {
                $stmt = $conn->prepare("UPDATE possible_improvements SET video_detail_id = ?, cycle_number = ?, improvement = ?, type_of_benefits = ?, user_id = ? WHERE id = ? AND video_id = ?");
            } else {
                $stmt = $conn->prepare("UPDATE possible_improvements SET video_detail_id = ?, cycle_number = ?, improvement = ?, type_of_benefits = ? WHERE id = ? AND video_id = ?");
            }
            
            if (!$stmt) {
                $errors[] = 'Database prepare error (UPDATE): ' . $conn->error;
                $success = false;
                continue;
            }
            
            if ($user_id !== null) {
                $stmt->bind_param("isssiii", $video_detail_id, $cycle_number, $improvement_text, $type_of_benefits, $user_id, $id, $video_id);
            } else {
                $stmt->bind_param("isssii", $video_detail_id, $cycle_number, $improvement_text, $type_of_benefits, $id, $video_id);
            }
            error_log("save_possible_improvement.php: Updating existing record with id: $id");
        } else {
            // Insert new record
            if ($user_id !== null) {
                $stmt = $conn->prepare("INSERT INTO possible_improvements (user_id, video_detail_id, cycle_number, improvement, type_of_benefits, video_id) VALUES (?, ?, ?, ?, ?, ?)");
            } else {
                $stmt = $conn->prepare("INSERT INTO possible_improvements (video_detail_id, cycle_number, improvement, type_of_benefits, video_id) VALUES (?, ?, ?, ?, ?)");
            }
            
            if (!$stmt) {
                $errors[] = 'Database prepare error (INSERT): ' . $conn->error;
                $success = false;
                continue;
            }
            
            if ($user_id !== null) {
                $stmt->bind_param("iisssi", $user_id, $video_detail_id, $cycle_number, $improvement_text, $type_of_benefits, $video_id);
            } else {
                $stmt->bind_param("isssi", $video_detail_id, $cycle_number, $improvement_text, $type_of_benefits, $video_id);
            }
            error_log("save_possible_improvement.php: Inserting new record");
        }
        
        if (!$stmt->execute()) {
            $errors[] = 'Database execute error: ' . $stmt->error;
            $success = false;
            continue;
        }
        
        $stmt->close();
    }
    
    if ($success) {
        $conn->commit();
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => true, 'message' => 'Improvements saved successfully']);
    } else {
        $conn->rollback();
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => implode(', ', $errors)]);
    }
    
} catch (Exception $e) {
    $conn->rollback();
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => 'Exception: ' . $e->getMessage()]);
}

$conn->close();
?>