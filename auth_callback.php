<?php
session_start();
header('Content-Type: text/html; charset=utf-8');
$cfg = require __DIR__ . '/graph_config.php';

// Basic state/err handling
if (isset($_GET['error'])) {
	echo 'Auth error: ' . htmlspecialchars($_GET['error_description'] ?? $_GET['error']);
	exit;
}
if (!isset($_GET['code']) || !isset($_GET['state']) || $_GET['state'] !== ($_SESSION['oauth_state'] ?? '')) {
	echo 'Invalid auth response';
	exit;
}

$tokenEndpoint = 'https://login.microsoftonline.com/' . ($cfg['tenant_id'] ?: 'common') . '/oauth2/v2.0/token';

$scopes = trim($cfg['scopes'] ?? '');
if ($scopes === '') {
    $scopes = 'openid profile offline_access Files.Read Files.Read.All';
}

$body = [
	'client_id' => $cfg['client_id'],
	'client_secret' => $cfg['client_secret'],
	'grant_type' => 'authorization_code',
	'code' => $_GET['code'],
	'redirect_uri' => $cfg['redirect_uri'],
	'scope' => $scopes,
];

$ch = curl_init($tokenEndpoint);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($body));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$res = curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

if ($http >= 400 || $res === false) {
	echo 'Token exchange failed: ' . htmlspecialchars($err) . ' HTTP ' . $http . '<br>' . htmlspecialchars($res);
	exit;
}

$data = json_decode($res, true);
if (!$data || !isset($data['access_token'])) {
	echo 'Invalid token response';
	exit;
}

// Store tokens in session (for demo); move to DB for production and store per user
$_SESSION['graph_access_token'] = $data['access_token'];
if (isset($data['refresh_token'])) {
	$_SESSION['graph_refresh_token'] = $data['refresh_token'];
}
$_SESSION['graph_token_expires'] = time() + (int)($data['expires_in'] ?? 3600);

echo '<script>window.close();</script>Logged in. You can close this window.';


