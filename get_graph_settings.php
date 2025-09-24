<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
// Ensure JSON-only output and suppress PHP notices/warnings from leaking into output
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

    // Drop legacy columns if present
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

    $res = $conn->query('SELECT * FROM azure_settings WHERE id = 1');
    $row = $res && $res->num_rows ? $res->fetch_assoc() : null;

    if (!$row) {
        echo json_encode(['success' => true, 'data' => null]);
        exit;
    }

    // Mask sensitive values for UI display
    $masked_secret = null;
    if (!empty($row['client_secret'])) {
        $len = strlen($row['client_secret']);
        $masked_secret = ($len <= 8) ? str_repeat('*', $len) : substr($row['client_secret'], 0, 2) . str_repeat('*', max(0, $len - 4)) . substr($row['client_secret'], -2);
    }

    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode([
        'success' => true,
        'data' => [
            'tenant_id' => $row['tenant_id'],
            'client_id' => $row['client_id'],
            'client_secret_masked' => $masked_secret,
            'secret_id' => $row['secret_id'],
            'object_id' => $row['object_id'],
            'redirect_uri' => $row['redirect_uri'],
            'scopes' => $row['scopes'],
            'has_secret' => !empty($row['client_secret'])
        ]
    ]);
} catch (Exception $e) {
    while (ob_get_level()) { ob_end_clean(); }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
