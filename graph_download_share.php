<?php
session_start();
error_reporting(0);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('zlib.output_compression', '0');
@set_time_limit(0);
ob_start();
header('Content-Type: application/json; charset=utf-8');

function respond($payload) {
    while (ob_get_level()) { ob_end_clean(); }
    $json = json_encode($payload);
    if ($json === false) { $json = '{"success":false,"error":"JSON encoding failed"}'; }
    echo $json;
    exit;
}

if (!isset($_SESSION['loggedin'])) {
    respond(['success' => false, 'error' => 'User not logged in.']);
}

$paths = __DIR__ . '/paths.php';
if (file_exists($paths)) {
    require_once $paths;
}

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
		throw new Exception('Token request failed: ' . $err . ' HTTP ' . $http);
	}
	$data = json_decode($res, true);
	if (!$data || !isset($data['access_token'])) {
		throw new Exception('Invalid token response');
	}
	return $data['access_token'];
}

function base64url_encode_no_padding($s) {
	return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function normalize_share_url($url) {
	$url = trim($url);
	if (isset($url[0]) && $url[0] === '@') {
		$url = substr($url, 1);
	}
	if ((substr($url, 0, 1) === '"' && substr($url, -1) === '"') || (substr($url, 0, 1) === "'" && substr($url, -1) === "'")) {
		$url = substr($url, 1, -1);
	}
	if (stripos($url, '<iframe') !== false) {
		if (preg_match('/src=\"([^\"]+)\"/i', $url, $m)) {
			$url = $m[1];
		}
	}
	// Convert SharePoint viewer URL formats like .../:v:/r/personal/... to direct site path
	// Supported prefixes: :v: (video), :u: (unknown/user), :f: (folder)
	if (preg_match('#^https?://([^/]+)/:([vuf]):/r/(.+)$#i', $url, $m)) {
		$host = $m[1];
		$rest = $m[3];
		$url = 'https://' . $host . '/' . $rest;
	}
	return $url;
}

function resolve_share_to_driveitem($accessToken, $shareUrl) {
	$encoded = base64url_encode_no_padding($shareUrl);
	$endpoint = "https://graph.microsoft.com/v1.0/shares/u!{$encoded}/driveItem";
	$ch = curl_init($endpoint);
	curl_setopt($ch, CURLOPT_HTTPHEADER, [
		'Authorization: Bearer ' . $accessToken,
		'Accept: application/json'
	]);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	$res = curl_exec($ch);
	$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err = curl_error($ch);
	curl_close($ch);
	if ($http >= 400 || $res === false) {
		throw new Exception('Resolve share failed: ' . $err . ' HTTP ' . $http . ' ' . $res);
	}
	$data = json_decode($res, true);
	if (!$data || !isset($data['@microsoft.graph.downloadUrl'])) {
		return $data; // return raw; caller may use id to call /content
	}
	return $data;
}

function resolve_by_site_path($accessToken, $fullUrl) {
	$u = parse_url($fullUrl);
	if (!$u || empty($u['host']) || empty($u['path'])) {
		throw new Exception('Invalid URL');
	}
	$host = $u['host'];
	$path = $u['path'];
	// Expecting /personal/{user}/Documents/... or /teams/{site}/Shared%20Documents/...
	$segments = array_values(array_filter(explode('/', $path)));
	if (count($segments) < 2) {
		throw new Exception('Unsupported URL path');
	}
	$rootSeg = $segments[0];
	if ($rootSeg !== 'personal' && $rootSeg !== 'teams' && $rootSeg !== 'sites') {
		throw new Exception('Unsupported SharePoint area: ' . $rootSeg);
	}
	// Site path is "/personal/{user}" or "/teams/{site}" or "/sites/{site}"
	$sitePath = '/' . $rootSeg . '/' . $segments[1];
	// Remainder is drive path (likely starts with Documents or Shared Documents)
	$drivePath = '';
	if (count($segments) > 2) {
		$drivePath = implode('/', array_slice($segments, 2));
	}
	// 1) Resolve site id
	$siteEndpoint = 'https://graph.microsoft.com/v1.0/sites/' . $host . ':' . $sitePath . ':/';
	$ch = curl_init($siteEndpoint);
	curl_setopt($ch, CURLOPT_HTTPHEADER, [ 'Authorization: Bearer ' . $accessToken, 'Accept: application/json' ]);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	$siteRes = curl_exec($ch);
	$siteHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($siteHttp >= 400 || !$siteRes) {
		throw new Exception('Resolve site failed HTTP ' . $siteHttp . ' ' . $siteRes);
	}
	$site = json_decode($siteRes, true);
	if (!$site || empty($site['id'])) {
		throw new Exception('Invalid site resolution');
	}
	$siteId = $site['id'];
	// 2) Resolve drive item by path
	$driveEndpoint = 'https://graph.microsoft.com/v1.0/sites/' . rawurlencode($siteId) . '/drive/root:/' . $drivePath;
	$ch = curl_init($driveEndpoint);
	curl_setopt($ch, CURLOPT_HTTPHEADER, [ 'Authorization: Bearer ' . $accessToken, 'Accept: application/json' ]);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	$drvRes = curl_exec($ch);
	$drvHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($drvHttp >= 400 || !$drvRes) {
		throw new Exception('Resolve drive item failed HTTP ' . $drvHttp . ' ' . $drvRes);
	}
	$item = json_decode($drvRes, true);
	return $item;
}

function download_via_url_to_temp($downloadUrl, $destPath) {
    $dir = dirname($destPath);
    if (!is_dir($dir)) { mkdir($dir, 0777, true); }
    $fp = fopen($destPath, 'w+b');
    if (!$fp) { throw new Exception('Cannot open destination for writing'); }
    $ch = curl_init($downloadUrl);
    curl_setopt($ch, CURLOPT_FILE, $fp);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'curl/7 GraphDownloader');
    $res = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fp);
    if ($http >= 400 || $res === false) {
        @unlink($destPath);
        throw new Exception('Download failed: ' . $err . ' HTTP ' . $http);
    }
    return $destPath;
}

function get_delegated_access_token($cfg) {
	if (!empty($_SESSION['graph_access_token']) && time() < (int)($_SESSION['graph_token_expires'] ?? 0)) {
		return $_SESSION['graph_access_token'];
	}
	// Try refresh
	if (!empty($_SESSION['graph_refresh_token'])) {
		$tokenEndpoint = 'https://login.microsoftonline.com/' . ($cfg['tenant_id'] ?: 'common') . '/oauth2/v2.0/token';
		$body = http_build_query([
			'client_id' => $cfg['client_id'],
			'client_secret' => $cfg['client_secret'],
			'grant_type' => 'refresh_token',
			'refresh_token' => $_SESSION['graph_refresh_token'],
			'scope' => $cfg['scopes'],
		]);
		$ch = curl_init($tokenEndpoint);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		$res = curl_exec($ch);
		$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		if ($http < 400 && $res) {
			$data = json_decode($res, true);
			if (!empty($data['access_token'])) {
				$_SESSION['graph_access_token'] = $data['access_token'];
				$_SESSION['graph_token_expires'] = time() + (int)($data['expires_in'] ?? 3600);
				if (!empty($data['refresh_token'])) {
					$_SESSION['graph_refresh_token'] = $data['refresh_token'];
				}
				return $_SESSION['graph_access_token'];
			}
		}
	}
	return null;
}

try {
    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $videoId = isset($body['video_id']) ? (int)$body['video_id'] : null;
    $shareUrl = isset($body['share_url']) ? normalize_share_url($body['share_url']) : null;
    if (!$videoId || !$shareUrl) {
        respond(['success' => false, 'error' => 'Missing video_id or share_url']);
    }

    // Prefer delegated token if available (no admin needed). Fallback to app-only.
    $token = get_delegated_access_token($cfg);
    if (!$token) {
        $token = get_app_access_token($cfg['tenant_id'], $cfg['client_id'], $cfg['client_secret']);
    }
    try {
        $item = resolve_share_to_driveitem($token, $shareUrl);
    } catch (Exception $e) {
        // Fallback: try path-based resolution for /personal/... URLs
        $item = resolve_by_site_path($token, $shareUrl);
    }

    $downloadUrl = $item['@microsoft.graph.downloadUrl'] ?? null;
    if (!$downloadUrl && isset($item['id'])) {
        // As a fallback, call /content to get redirect
        $endpoint = 'https://graph.microsoft.com/v1.0/drives/' . $item['parentReference']['driveId'] . '/items/' . $item['id'] . '/content';
        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $token,
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $res = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect = null;
        if (preg_match('/Location:\s*(\S+)/i', $res, $m)) {
            $redirect = trim($m[1]);
        }
        curl_close($ch);
        if ($http >= 300 && $http < 400 && $redirect) {
            $downloadUrl = $redirect;
        }
    }

    if (!$downloadUrl) {
        respond(['success' => false, 'error' => 'Could not obtain download URL from Graph.']);
    }

    // Deduplicate per session+share URL
    if (function_exists('vc_get_session_temp_dir')) {
        $tempBase = vc_get_session_temp_dir();
    } else {
        $tempBase = __DIR__ . '/temp/' . session_id();
        if (!is_dir($tempBase)) { @mkdir($tempBase, 0777, true); }
    }
    $hash = sha1($shareUrl);
    $preferred = $tempBase . '/video_' . $videoId . '_' . $hash . '.mp4';

    if (is_file($preferred) && filesize($preferred) > 10000) {
        $filePath = $preferred;
    } else {
        download_via_url_to_temp($downloadUrl, $preferred);
        $filePath = $preferred;
    }
    if (function_exists('vc_store_session_temp_dir')) {
        vc_store_session_temp_dir();
    } else {
        $_SESSION['temp_video_path'] = realpath(dirname($filePath));
    }

    respond([
        'success' => true,
        'temp_video_url' => $filePath
    ]);
} catch (Exception $e) {
    respond(['success' => false, 'error' => $e->getMessage()]);
}
