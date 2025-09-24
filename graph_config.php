<?php
// Azure AD / Microsoft Graph configuration provider.
// Combines .env values with optional overrides from the database (azure_settings.id = 1).

$config = require __DIR__ . '/config.php';
$azure = $config['azure'] ?? [];

try {
    $conn = @require __DIR__ . '/db.php';
    if ($conn instanceof mysqli) {
        $res = @$conn->query("SELECT tenant_id, client_id, client_secret, redirect_uri, scopes FROM azure_settings WHERE id = 1");
        if ($res && ($row = $res->fetch_assoc())) {
            foreach (['tenant_id','client_id','client_secret','redirect_uri','scopes'] as $k) {
                if (!empty($row[$k])) { $azure[$k] = $row[$k]; }
            }
        }
    }
} catch (Throwable $e) {
    // Swallow any config lookup errors; fall back to .env values
}

return $azure;
