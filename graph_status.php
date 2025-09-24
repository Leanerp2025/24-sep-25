<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
// Ensure JSON-only output and suppress notices/warnings
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ob_start();
header('Cache-Control: no-cache, must-revalidate');
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');

// Safely load config (optional); do not fail if missing or DB unavailable
$cfg = [];
try {
    $cfgFile = __DIR__ . '/graph_config.php';
    if (is_readable($cfgFile)) {
        $tmp = @include $cfgFile;
        if (is_array($tmp)) { $cfg = $tmp; }
    }
} catch (Throwable $e) {
    // Ignore config load errors for status endpoint
}

$status = [
    'delegated' => [
        'has_access_token' => !empty($_SESSION['graph_access_token']),
        'expires_at' => $_SESSION['graph_token_expires'] ?? null,
        'has_refresh_token' => !empty($_SESSION['graph_refresh_token']),
    ],
];

// Quick probe to Graph using delegated token if present
if (!empty($_SESSION['graph_access_token']) && time() < (int)($_SESSION['graph_token_expires'] ?? 0)) {
    $ch = curl_init('https://graph.microsoft.com/v1.0/me/drive');
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $_SESSION['graph_access_token'],
        'Accept: application/json'
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $res = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $status['delegated']['probe_http'] = $http;
    $status['delegated']['probe_ok'] = ($http >= 200 && $http < 300);
}

while (ob_get_level()) { ob_end_clean(); }
echo json_encode(['success' => true, 'status' => $status]);


