<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['loggedin'])) {
	echo json_encode(['success' => false, 'error' => 'Not logged in']);
	exit;
}

$key = isset($_GET['key']) ? basename($_GET['key']) : '';
if (!$key) {
	echo json_encode(['success' => false, 'error' => 'Missing key']);
	exit;
}

$path = __DIR__ . '/temp/' . session_id() . '/' . $key;
if (!is_file($path)) {
	echo json_encode(['success' => true, 'status' => 'pending', 'downloaded' => 0, 'total' => 0]);
	exit;
}

$json = @file_get_contents($path);
$data = $json ? json_decode($json, true) : null;
if (!$data) {
	echo json_encode(['success' => true, 'status' => 'pending', 'downloaded' => 0, 'total' => 0]);
	exit;
}

echo json_encode(['success' => true] + $data);


