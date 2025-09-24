<?php
session_start();

if (!isset($_SESSION['loggedin'])) {
    http_response_code(401);
    echo 'Unauthorized';
    exit;
}

$cfg = require __DIR__ . '/graph_config.php';

$tenant = $cfg['tenant_id'] ?: 'common';
$clientId = $cfg['client_id'];

// Compute callback specifically for admin consent
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$redirectUri = $scheme . '://' . $host . $base . '/admin_consent_callback.php';

if (!$tenant || !$clientId || !$redirectUri) {
    echo 'Missing Azure settings. Please configure Client ID and Directory (tenant) ID.';
    exit;
}

$state = bin2hex(random_bytes(16));
$_SESSION['admin_consent_state'] = $state;

$adminConsentUrl = 'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/v2.0/adminconsent?' . http_build_query([
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri,
    'state' => $state,
]);

header('Location: ' . $adminConsentUrl);
exit;
