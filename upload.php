<?php
// Harden output: suppress display errors and ensure clean JSON
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
if (session_status() === PHP_SESSION_NONE) { session_start(); }
ob_start();
header('Content-Type: application/json; charset=utf-8');

$conn = require 'db.php';

function get_video_by_id($id, $conn) {
    $stmt = $conn->prepare("SELECT id, name FROM videos WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    return $result->fetch_assoc();
}

function handle_delete($conn) {
    if (!isset($_GET['id'])) {
        echo json_encode(['success' => false, 'error' => 'No video ID provided.']);
        exit;
    }
    $id = $_GET['id'];
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    // Verify ownership before delete
    $video = null;
    if ($userId) {
        $stmt0 = $conn->prepare("SELECT id FROM videos WHERE id = ? AND user_id = ?");
        $stmt0->bind_param("ii", $id, $userId);
        $stmt0->execute();
        $res0 = $stmt0->get_result();
        $video = $res0 ? $res0->fetch_assoc() : null;
        $stmt0->close();
    } else {
        $video = get_video_by_id($id, $conn);
    }

    if ($video) {
        // Delete file from server
            // File deletion logic removed since we no longer store video_path

        // Delete record from database (owner only)
        if ($userId) {
            $stmt = $conn->prepare("DELETE FROM videos WHERE id = ? AND user_id = ?");
            $stmt->bind_param("ii", $id, $userId);
        } else {
            $stmt = $conn->prepare("DELETE FROM videos WHERE id = ?");
            $stmt->bind_param("i", $id);
        }
        if ($stmt->execute()) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Failed to delete video from database.']);
        }
        $stmt->close();
    } else {
        echo json_encode(['success' => false, 'error' => 'Video not found.']);
    }
}

function handle_list_videos($conn) {
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    if ($userId) {
        $stmt = $conn->prepare("SELECT id, name FROM videos WHERE user_id = ? ORDER BY id DESC");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $videos = [];
        while ($row = $res->fetch_assoc()) { $videos[] = $row; }
        $stmt->close();
        echo json_encode($videos);
    } else {
        // Fallback (should not happen in authenticated flows)
        $result = $conn->query("SELECT id, name FROM videos ORDER BY id DESC");
        $videos = [];
        while ($row = $result->fetch_assoc()) { $videos[] = $row; }
        echo json_encode($videos);
    }
}

function handle_add_video($conn) {
    error_log("handle_add_video: Received POST data: " . print_r($_POST, true));

    try {
        // Ensure videos table exists
        try {
            $tbl = $conn->query("SHOW TABLES LIKE 'videos'");
            if (!$tbl || $tbl->num_rows === 0) {
                @$conn->query("CREATE TABLE videos (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    user_id INT UNSIGNED NULL,
                    video_path VARCHAR(1024) NULL,
                    file_size BIGINT NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_videos_user_id (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            // Ensure videos.user_id exists
            $res = $conn->query("SHOW COLUMNS FROM videos LIKE 'user_id'");
            if (!$res || $res->num_rows === 0) {
                @$conn->query("ALTER TABLE videos ADD COLUMN user_id INT UNSIGNED NULL AFTER id");
                @$conn->query("ALTER TABLE videos ADD INDEX idx_videos_user_id (user_id)");
                @$conn->query("ALTER TABLE videos ADD CONSTRAINT fk_videos_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE");
            }
        } catch (Exception $e) { /* ignore ensure errors */ }

        $videoName = isset($_POST['videoName']) ? trim($_POST['videoName']) : '';
        if ($videoName === '') {
            while (ob_get_level()) { ob_end_clean(); }
            echo json_encode(['success' => false, 'error' => 'Video name cannot be empty.']);
            exit;
        }
        if (strlen($videoName) > 255) {
            while (ob_get_level()) { ob_end_clean(); }
            echo json_encode(['success' => false, 'error' => 'Video name must be less than 255 characters.']);
            exit;
        }

        // Prevent duplicate names per user
        $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
        if ($userId) {
            $checkStmt = $conn->prepare("SELECT id FROM videos WHERE name = ? AND user_id = ? LIMIT 1");
        } else {
            $checkStmt = $conn->prepare("SELECT id FROM videos WHERE name = ? AND user_id IS NULL LIMIT 1");
        }
        if ($checkStmt) {
            if ($userId) { $checkStmt->bind_param("si", $videoName, $userId); }
            else { $checkStmt->bind_param("s", $videoName); }
            $checkStmt->execute();
            $result = $checkStmt->get_result();
            if ($result && $result->num_rows > 0) {
                $checkStmt->close();
                while (ob_get_level()) { ob_end_clean(); }
                echo json_encode(['success' => false, 'error' => 'A video with this name already exists. Please choose a different name.']);
                exit;
            }
            $checkStmt->close();
        }

        // Insert video name into database with proper defaults
        $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
        if ($userId) {
            $stmt = $conn->prepare("INSERT INTO videos (name, user_id, video_path, file_size, created_at) VALUES (?, ?, NULL, NULL, NOW())");
            $stmt->bind_param("si", $videoName, $userId);
        } else {
            $stmt = $conn->prepare("INSERT INTO videos (name, video_path, file_size, created_at) VALUES (?, NULL, NULL, NOW())");
            $stmt->bind_param("s", $videoName);
        }

        if ($stmt && $stmt->execute()) {
            $newVideoId = $conn->insert_id;
            error_log("upload.php: New video capture created with ID = " . $newVideoId . ", name = " . $videoName);
            while (ob_get_level()) { ob_end_clean(); }
            echo json_encode([
                'success' => true,
                'message' => 'Video capture created successfully! You can now upload the video file.',
                'video_id' => $newVideoId,
                'video_name' => $videoName,
                'file_size' => null,
                'created_at' => date('Y-m-d H:i:s')
            ]);
            exit;
        } else {
            $err = $stmt ? $stmt->error : $conn->error;
            if ($stmt) { $stmt->close(); }
            while (ob_get_level()) { ob_end_clean(); }
            echo json_encode(['success' => false, 'error' => 'Database error: ' . $err]);
            exit;
        }
    } catch (Exception $e) {
        error_log("handle_add_video: Exception caught: " . $e->getMessage());
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
        exit;
    }
}

function handle_add_details($conn) {
    $video_id = $_POST['video_id'];
    $operator_name = $_POST['operator_name'];
    $description = $_POST['description'];
    $va_nva_enva = $_POST['va_nva_enva'];
    $possible_improvements = $_POST['possible_improvements'];
    $start_time = $_POST['start_time'];
    $end_time = $_POST['end_time'];

    $stmt = $conn->prepare("INSERT INTO video_details (video_id, operator_name, description, va_nva_enva, possible_improvements, start_time, end_time) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("issssss", $video_id, $operator_name, $description, $va_nva_enva, $possible_improvements, $start_time, $end_time);

    if ($stmt->execute()) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Database error: ' . $stmt->error]);
    }
    $stmt->close();
}

function handle_get_details($conn) {
    $video_id = $_GET['video_id'];
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    // Ensure the video belongs to current user
    if ($userId) {
        $own = $conn->prepare("SELECT 1 FROM videos WHERE id = ? AND user_id = ?");
        $own->bind_param('ii', $video_id, $userId);
        $own->execute();
        $ownRes = $own->get_result();
        if (!$ownRes || $ownRes->num_rows === 0) {
            echo json_encode(['success' => false, 'error' => 'Not authorized for this video']);
            return;
        }
        $own->close();
    }
    $stmt = $conn->prepare("SELECT * FROM video_details WHERE video_id = ? ORDER BY id DESC");
    $stmt->bind_param("i", $video_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $details = [];
    while ($row = $result->fetch_assoc()) {
        $details[] = $row;
    }
    echo json_encode(['success' => true, 'data' => $details]);
}

function handle_delete_detail($conn) {
    if (!isset($_GET['id'])) {
        echo json_encode(['success' => false, 'error' => 'No detail ID provided.']);
        exit;
    }
    $id = $_GET['id'];
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    // Verify ownership by joining to videos
    if ($userId) {
        $own = $conn->prepare("SELECT 1 FROM video_details vd JOIN videos v ON v.id = vd.video_id WHERE vd.id = ? AND v.user_id = ? LIMIT 1");
        $own->bind_param('ii', $id, $userId);
        $own->execute();
        $ownRes = $own->get_result();
        if (!$ownRes || $ownRes->num_rows === 0) {
            echo json_encode(['success' => false, 'error' => 'Not authorized']);
            return;
        }
        $own->close();
    }
    $stmt = $conn->prepare("DELETE FROM video_details WHERE id = ?");
    $stmt->bind_param("i", $id);
    if ($stmt->execute()) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to delete detail from database.']);
    }
    $stmt->close();
}

function handle_add_organization($conn) {
    // Ensure table exists
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'organizations'");
        if (!$tbl || $tbl->num_rows === 0) {
            @$conn->query("CREATE TABLE organizations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                user_id INT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_org_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        // Ensure user_id column exists (idempotent)
        $res = $conn->query("SHOW COLUMNS FROM organizations LIKE 'user_id'");
        if (!$res || $res->num_rows === 0) {
            @$conn->query("ALTER TABLE organizations ADD COLUMN user_id INT UNSIGNED NULL AFTER id");
            @$conn->query("ALTER TABLE organizations ADD INDEX idx_org_user_id (user_id)");
            @$conn->query("ALTER TABLE organizations ADD CONSTRAINT fk_org_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL");
        }
    } catch (Exception $e) { /* ignore ensure errors */ }

    $organizationName = isset($_POST['organizationName']) ? trim($_POST['organizationName']) : '';
    if ($organizationName === '') {
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Organization name cannot be empty.']);
        exit;
    }
    if (strlen($organizationName) > 255) {
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Organization name must be less than 255 characters.']);
        exit;
    }

    // Prevent duplicates per user
    $dup = null;
    if (isset($_SESSION['id']) || isset($_SESSION['user_id'])) {
        $userId = $_SESSION['id'] ?? $_SESSION['user_id'];
        $dup = $conn->prepare("SELECT id FROM organizations WHERE name = ? AND user_id = ? LIMIT 1");
    } else {
        $dup = $conn->prepare("SELECT id FROM organizations WHERE name = ? AND user_id IS NULL LIMIT 1");
    }
    if ($dup) {
        if (isset($userId)) { $dup->bind_param("si", $organizationName, $userId); }
        else { $dup->bind_param("s", $organizationName); }
        $dup->execute();
        $dupRes = $dup->get_result();
        if ($dupRes && $dupRes->num_rows > 0) {
            $dup->close();
            while (ob_get_level()) { ob_end_clean(); }
            echo json_encode(['success' => false, 'error' => 'An organization with this name already exists.']);
            exit;
        }
        $dup->close();
    }

    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    if ($userId) {
        $stmt = $conn->prepare("INSERT INTO organizations (name, user_id) VALUES (?, ?)");
        $stmt->bind_param("si", $organizationName, $userId);
    } else {
        $stmt = $conn->prepare("INSERT INTO organizations (name) VALUES (?)");
        $stmt->bind_param("s", $organizationName);
    }

    if ($stmt && $stmt->execute()) {
        $stmt->close();
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => true, 'message' => 'Organization added successfully.']);
        exit;
    } else {
        $err = $stmt ? $stmt->error : $conn->error;
        if ($stmt) { $stmt->close(); }
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Database error: ' . $err]);
        exit;
    }
}

function handle_list_organizations($conn) {
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    if ($userId) {
        $stmt = $conn->prepare("SELECT id, name FROM organizations WHERE user_id = ? ORDER BY name ASC");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $organizations = [];
        while ($row = $res->fetch_assoc()) {
            $organizations[] = ['id' => $row['id'], 'name' => $row['name']];
        }
        $stmt->close();
        echo json_encode($organizations);
    } else {
        $result = $conn->query("SELECT id, name FROM organizations ORDER BY name ASC");
        $organizations = [];
        while ($row = $result->fetch_assoc()) {
            $organizations[] = ['id' => $row['id'], 'name' => $row['name']];
        }
        echo json_encode($organizations);
    }
}

function handle_add_folder($conn) {
    // Ensure folders table exists
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'folders'");
        if (!$tbl || $tbl->num_rows === 0) {
            @$conn->query("CREATE TABLE folders (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                user_id INT UNSIGNED NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_folder_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        // Ensure user_id column exists
        $res = $conn->query("SHOW COLUMNS FROM folders LIKE 'user_id'");
        if (!$res || $res->num_rows === 0) {
            @$conn->query("ALTER TABLE folders ADD COLUMN user_id INT UNSIGNED NULL AFTER id");
            @$conn->query("ALTER TABLE folders ADD INDEX idx_folder_user_id (user_id)");
            @$conn->query("ALTER TABLE folders ADD CONSTRAINT fk_folder_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL");
        }
    } catch (Exception $e) { /* ignore ensure errors */ }

    $folderName = isset($_POST['folderName']) ? trim($_POST['folderName']) : '';
    if ($folderName === '') {
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Folder name is required.']);
        exit;
    }
    if (strlen($folderName) > 255) {
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Folder name must be less than 255 characters.']);
        exit;
    }

    // Prevent duplicates per user
    $dup = null;
    if (isset($_SESSION['id']) || isset($_SESSION['user_id'])) {
        $userId = $_SESSION['id'] ?? $_SESSION['user_id'];
        $dup = $conn->prepare("SELECT id FROM folders WHERE name = ? AND user_id = ? LIMIT 1");
    } else {
        $dup = $conn->prepare("SELECT id FROM folders WHERE name = ? AND user_id IS NULL LIMIT 1");
    }
    if ($dup) {
        if (isset($userId)) { $dup->bind_param("si", $folderName, $userId); }
        else { $dup->bind_param("s", $folderName); }
        $dup->execute();
        $dupRes = $dup->get_result();
        if ($dupRes && $dupRes->num_rows > 0) {
            $dup->close();
            while (ob_get_level()) { ob_end_clean(); }
            echo json_encode(['success' => false, 'error' => 'A folder with this name already exists.']);
            exit;
        }
        $dup->close();
    }

    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    if ($userId) {
        $stmt = $conn->prepare("INSERT INTO folders (name, user_id) VALUES (?, ?)");
        $stmt->bind_param("si", $folderName, $userId);
    } else {
        $stmt = $conn->prepare("INSERT INTO folders (name) VALUES (?)");
        $stmt->bind_param("s", $folderName);
    }

    if ($stmt && $stmt->execute()) {
        $stmt->close();
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => true, 'message' => 'Folder added successfully.']);
        exit;
    } else {
        $err = $stmt ? $stmt->error : $conn->error;
        if ($stmt) { $stmt->close(); }
        while (ob_get_level()) { ob_end_clean(); }
        echo json_encode(['success' => false, 'error' => 'Database error: ' . $err]);
        exit;
    }
}

function handle_list_folders($conn) {
    $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
    if ($userId) {
        $stmt = $conn->prepare("SELECT id, name FROM folders WHERE user_id = ? ORDER BY name ASC");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $folders = [];
        while ($row = $res->fetch_assoc()) {
            $folders[] = ['id' => $row['id'], 'name' => $row['name']];
        }
        $stmt->close();
        echo json_encode(['success' => true, 'data' => $folders]);
    } else {
        $result = $conn->query("SELECT id, name FROM folders ORDER BY name ASC");
        $folders = [];
        while ($row = $result->fetch_assoc()) {
            $folders[] = ['id' => $row['id'], 'name' => $row['name']];
        }
        echo json_encode(['success' => true, 'data' => $folders]);
    }
}

$action = $_REQUEST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    switch ($action) {
        case 'add_organization':
            handle_add_organization($conn);
            break;
        case 'add_folder': 
            handle_add_folder($conn);
            break;
        case 'add_video':
            handle_add_video($conn);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Invalid POST action.']);
    }
} else {
    switch ($action) {
        case 'list_videos':
            handle_list_videos($conn);
            break;
        case 'list_organizations':
            handle_list_organizations($conn);
            break;
        case 'list_folders':
            handle_list_folders($conn);
            break;
        case 'delete':
            handle_delete($conn);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Invalid GET action.']);
    }
}

$conn->close();