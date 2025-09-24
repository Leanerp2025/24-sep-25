<?php
session_start();
header('Content-Type: application/json');

// Application (client credentials) token for server-side downloads
// Requires application permissions (Sites.Read.All or Files.Read.All) with admin consent

$cfg = require __DIR__ . '/graph_config.php';

function get_app_access_token($tenantId, $clientId, $clientSecret) {
	$tokenEndpoint = "https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token";
	$body = http_build_query([
		'client_id' => $clientId,
		'client_secret' => $clientSecret,
		'scope' => 'https://graph.microsoft.com/.default',
		'grant_type' => 'client_credentials',
	]);

	$ch = curl_init($tokenEndpoint);
	curl_setopt($ch, CURLOPT_POST, true);
	curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	$res = curl_exec($ch);
	$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err = curl_error($ch);
	curl_close($ch);

	if ($http >= 400 || $res === false) {
		throw new Exception('Token request failed: ' . $err . ' HTTP ' . $http . ' ' . $res);
	}
	$data = json_decode($res, true);
	if (!$data || !isset($data['access_token'])) {
		throw new Exception('Invalid token response');
	}
	return $data['access_token'];
}

try {
	$token = get_app_access_token($cfg['tenant_id'], $cfg['client_id'], $cfg['client_secret']);
	echo json_encode(['success' => true, 'access_token' => $token]);
} catch (Exception $e) {
	echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}


