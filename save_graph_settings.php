<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
// Suppress notices/warnings in output and ensure JSON-only responses
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
header('Cache-Control: no-cache, must-revalidate');
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');

if (!isset($_SESSION['loggedin'])) {
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/db.php';

function ensure_graph_settings_table($conn) {
    // Create table without admin_consent_* columns
    $sql = "CREATE TABLE IF NOT EXISTS azure_settings (
        id INT PRIMARY KEY DEFAULT 1,
        user_id INT UNSIGNED NULL,
        tenant_id VARCHAR(64) NULL,
        client_id VARCHAR(64) NULL,
        client_secret TEXT NULL,
        secret_id VARCHAR(128) NULL,
        object_id VARCHAR(128) NULL,
        redirect_uri VARCHAR(255) NULL,
        scopes TEXT NULL,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $conn->query($sql);

    // Drop legacy columns if they exist
    $res = $conn->query("SHOW COLUMNS FROM azure_settings LIKE 'admin_consent_granted'");
    if ($res && $res->num_rows > 0) {
        $conn->query("ALTER TABLE azure_settings DROP COLUMN admin_consent_granted");
    }
    $res = $conn->query("SHOW COLUMNS FROM azure_settings LIKE 'admin_consent_at'");
    if ($res && $res->num_rows > 0) {
        $conn->query("ALTER TABLE azure_settings DROP COLUMN admin_consent_at");
    }

    // Ensure user_id column, index, and FK
    $res = $conn->query("SHOW COLUMNS FROM azure_settings LIKE 'user_id'");
    if (!$res || $res->num_rows === 0) {
        $conn->query("ALTER TABLE azure_settings ADD COLUMN user_id INT UNSIGNED NULL AFTER id");
    }
    // Add index if missing
    $res = $conn->query("SHOW INDEX FROM azure_settings WHERE Key_name = 'idx_azure_user_id'");
    if (!$res || $res->num_rows === 0) {
        @$conn->query("ALTER TABLE azure_settings ADD INDEX idx_azure_user_id (user_id)");
    }
    // Add FK if not already present (avoid duplicate constraint name error)
    $fkCheck = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'azure_settings' AND CONSTRAINT_NAME = 'fk_azure_user_id'");
    if (!$fkCheck || $fkCheck->num_rows === 0) {
        @$conn->query("ALTER TABLE azure_settings ADD CONSTRAINT fk_azure_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL");
    }
}

try {
    if (!$conn) {
        throw new Exception('DB connection failed');
    }
    ensure_graph_settings_table($conn);

    // Support application/json or form-urlencoded
    $input = [];
    $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $input = json_decode($raw, true) ?: [];
    } else {
        $input = $_POST;
    }

    $tenant_id = trim($input['tenant_id'] ?? $input['directory_id'] ?? '');
    $client_id = trim($input['client_id'] ?? '');
    $client_secret = $input['client_secret'] ?? '';
    $secret_id = trim($input['secret_id'] ?? '');
    $object_id = trim($input['object_id'] ?? '');
    $redirect_uri = trim($input['redirect_uri'] ?? '');
    $scopes = trim($input['scopes'] ?? 'openid profile offline_access Files.Read Files.Read.All');
    $user_id = isset($_SESSION['id']) ? intval($_SESSION['id']) : null;

    if (empty($redirect_uri)) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
        $redirect_uri = $scheme . '://' . $host . $base . '/auth_callback.php';
    }

    // Get existing for preserving secret if empty
    $existing = $conn->query('SELECT client_secret FROM azure_settings WHERE id = 1');
    $existing_secret = null;
    if ($existing && $existing->num_rows) {
        $existing_secret = ($existing->fetch_assoc())['client_secret'] ?? null;
    }

    if ($client_secret === '' || $client_secret === null) {
        $client_secret = $existing_secret; // preserve
    }

    // Upsert row id=1
    $stmt = $conn->prepare("INSERT INTO azure_settings (id, user_id, tenant_id, client_id, client_secret, secret_id, object_id, redirect_uri, scopes)
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), tenant_id=VALUES(tenant_id), client_id=VALUES(client_id), client_secret=VALUES(client_secret), secret_id=VALUES(secret_id), object_id=VALUES(object_id), redirect_uri=VALUES(redirect_uri), scopes=VALUES(scopes)");
    $stmt->bind_param('isssssss', $user_id, $tenant_id, $client_id, $client_secret, $secret_id, $object_id, $redirect_uri, $scopes);
    $ok = $stmt->execute();
    $stmt->close();

    if (!$ok) {
        throw new Exception('Failed to save settings');
    }

    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => true, 'message' => 'Azure settings saved']);
} catch (Exception $e) {
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
