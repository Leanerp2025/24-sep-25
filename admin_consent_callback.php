<?php
session_start();
header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/db.php';

// Validate state
if (!isset($_GET['state']) || $_GET['state'] !== ($_SESSION['admin_consent_state'] ?? '')) {
    echo 'Invalid state for admin consent.';
    exit;
}

if (isset($_GET['error'])) {
    $err = htmlspecialchars($_GET['error_description'] ?? $_GET['error']);
    echo 'Admin consent failed: ' . $err;
    exit;
}

try {
    if (!$conn) {
        throw new Exception('DB connection failed');
    }
    // Ensure table exists with minimal schema (no admin_consent_* columns)
    $conn->query("CREATE TABLE IF NOT EXISTS azure_settings (
        id INT PRIMARY KEY DEFAULT 1,
        tenant_id VARCHAR(64) NULL,
        client_id VARCHAR(64) NULL,
        client_secret TEXT NULL,
        secret_id VARCHAR(128) NULL,
        object_id VARCHAR(128) NULL,
        redirect_uri VARCHAR(255) NULL,
        scopes TEXT NULL,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Legacy columns are intentionally not used anymore. Nothing to update here.
} catch (Exception $e) {
    echo 'Failed to record admin consent: ' . htmlspecialchars($e->getMessage());
    exit;
}

echo '<script>window.close();</script>Admin consent granted. You can close this window.';
