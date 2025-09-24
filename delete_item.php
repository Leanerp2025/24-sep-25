<?php
session_start();
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
require_once 'db.php';

header('Content-Type: application/json; charset=utf-8');

$response = ['success' => false, 'error' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_SESSION['loggedin'])) {
        $response['error'] = 'Not authenticated';
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($response);
        exit;
    }
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    if (!$userId) {
        $response['error'] = 'User not identified in session';
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($response);
        exit;
    }
    $id = $_POST['id'] ?? null;
    $type = $_POST['type'] ?? null;

    if (!$id || !$type) {
        $response['error'] = 'ID and type are required.';
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode($response);
        exit;
    }

    $stmt = null;
    $table = '';
    $id_column = 'id'; // Default ID column name

    switch ($type) {
        case 'organization':
            $table = 'organizations';
            break;
        case 'folder':
            $table = 'folders';
            break;
        case 'video':
            $table = 'videos';
            // File deletion logic removed since we no longer store video_path
            break;
        case 'video_detail':
            $table = 'video_details';
            break;
        case 'possible_improvement':
            $table = 'possible_improvements';
            break;
    }

    if (!empty($table)) {
        switch ($type) {
            case 'organization':
                $stmt = $conn->prepare("DELETE FROM organizations WHERE id = ? AND user_id = ?");
                if ($stmt) { $stmt->bind_param('ii', $id, $userId); }
                break;
            case 'folder':
                $stmt = $conn->prepare("DELETE FROM folders WHERE id = ? AND user_id = ?");
                if ($stmt) { $stmt->bind_param('ii', $id, $userId); }
                break;
            case 'video':
                $stmt = $conn->prepare("DELETE FROM videos WHERE id = ? AND user_id = ?");
                if ($stmt) { $stmt->bind_param('ii', $id, $userId); }
                break;
            case 'video_detail':
                // Verify ownership via join, then delete
                $own = $conn->prepare("SELECT vd.video_id FROM video_details vd JOIN videos v ON v.id = vd.video_id WHERE vd.id = ? AND v.user_id = ? LIMIT 1");
                if ($own) {
                    $own->bind_param('ii', $id, $userId);
                    $own->execute();
                    $ownRes = $own->get_result();
                    if ($ownRes && $ownRes->num_rows > 0) {
                        // Ensure FK on possible_improvements.video_detail_id is NOT CASCADE
                        try {
                            // Get current database name
                            $dbRes = $conn->query("SELECT DATABASE() AS db");
                            $dbRow = $dbRes ? $dbRes->fetch_assoc() : null;
                            $dbName = $dbRow ? $dbRow['db'] : null;
                            if ($dbName) {
                                $q = "SELECT rc.CONSTRAINT_NAME, rc.DELETE_RULE
                                      FROM information_schema.REFERENTIAL_CONSTRAINTS rc
                                      WHERE rc.CONSTRAINT_SCHEMA = '" . $conn->real_escape_string($dbName) . "'
                                        AND rc.TABLE_NAME = 'possible_improvements'
                                        AND rc.REFERENCED_TABLE_NAME = 'video_details'";
                                $fkRes = $conn->query($q);
                                if ($fkRes && $fkRes->num_rows > 0) {
                                    while ($fkRow = $fkRes->fetch_assoc()) {
                                        if (strtoupper($fkRow['DELETE_RULE']) === 'CASCADE') {
                                            $fkName = $fkRow['CONSTRAINT_NAME'];
                                            // Drop and recreate FK with ON DELETE SET NULL
                                            @ $conn->query("ALTER TABLE possible_improvements DROP FOREIGN KEY `" . $conn->real_escape_string($fkName) . "`");
                                            @ $conn->query("ALTER TABLE possible_improvements MODIFY video_detail_id INT NULL");
                                            // Recreate FK - use same name
                                            @ $conn->query("ALTER TABLE possible_improvements ADD CONSTRAINT `" . $conn->real_escape_string($fkName) . "` FOREIGN KEY (video_detail_id) REFERENCES video_details(id) ON DELETE SET NULL ON UPDATE CASCADE");
                                        }
                                    }
                                }
                            }
                        } catch (Exception $e) {
                            // Safe to ignore - best-effort schema enforcement
                        }
                        // Before deleting the video detail, detach any improvements referencing it
                        // 1) Ensure column allows NULL (safe to attempt regardless)
                        @ $conn->query("ALTER TABLE possible_improvements MODIFY video_detail_id INT NULL");
                        // 2) Set referencing improvements to NULL so they are preserved
                        $nullStmt = $conn->prepare("UPDATE possible_improvements SET video_detail_id = NULL WHERE video_detail_id = ?");
                        if ($nullStmt) {
                            $nullStmt->bind_param('i', $id);
                            @ $nullStmt->execute();
                            $nullStmt->close();
                        }
                        // Now delete the video detail record
                        $stmt = $conn->prepare("DELETE FROM video_details WHERE id = ?");
                        if ($stmt) { $stmt->bind_param('i', $id); }
                    }
                    $own->close();
                }
                break;
            case 'possible_improvement':
                // Verify ownership via video_id join
                $own = $conn->prepare("SELECT 1 FROM possible_improvements pi JOIN videos v ON v.id = pi.video_id WHERE pi.id = ? AND v.user_id = ? LIMIT 1");
                if ($own) {
                    $own->bind_param('ii', $id, $userId);
                    $own->execute();
                    $ownRes = $own->get_result();
                    if ($ownRes && $ownRes->num_rows > 0) {
                        $stmt = $conn->prepare("DELETE FROM possible_improvements WHERE id = ?");
                        if ($stmt) { $stmt->bind_param('i', $id); }
                    }
                    $own->close();
                }
                break;
        }

        if ($stmt) {
            if ($stmt->execute()) {
                if ($stmt->affected_rows > 0) {
                    $response['success'] = true;
                    $response['message'] = ucfirst($type) . ' deleted successfully.';
                } else {
                    $response['error'] = ucfirst($type) . ' not found or not authorized.';
                }
            } else {
                $response['error'] = 'Database error: ' . $stmt->error;
            }
            $stmt->close();
        } else if (empty($response['success'])) {
            $response['error'] = $response['error'] ?: ('Failed to prepare statement for ' . $type);
        }
    }
} else {
    $response['error'] = 'Invalid request method.';
}

$conn->close();
$json = json_encode($response);
while (ob_get_level()) { ob_end_clean(); }
echo $json;
exit;
?>