<?php
session_start();
$cfg = require __DIR__ . '/graph_config.php';

$tenant = $cfg['tenant_id'] ?: 'common';
$authorize = 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/authorize';

// Ensure scopes are present; default to common Graph delegated scopes if missing
$scopes = trim($cfg['scopes'] ?? '');
if ($scopes === '') {
    $scopes = 'openid profile offline_access Files.Read Files.Read.All';
}

$params = [
    'client_id' => $cfg['client_id'],
    'response_type' => 'code',
    'redirect_uri' => $cfg['redirect_uri'],
    'response_mode' => 'query',
    'scope' => $scopes,
    'state' => bin2hex(random_bytes(16)),
];

$_SESSION['oauth_state'] = $params['state'];

$url = $authorize . '?' . http_build_query($params);
header('Location: ' . $url);
exit;


