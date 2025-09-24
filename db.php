<?php
// Shared MySQLi connection. Returns the mysqli instance and exposes $conn for backward compatibility.
$config = require __DIR__ . '/config.php';
$db = $config['db'];

$mysqli = @new mysqli($db['host'], $db['username'], $db['password'], $db['database']);
if ($mysqli->connect_error) {
    http_response_code(500);
    die('Database connection failed: ' . $mysqli->connect_error);
}
$mysqli->set_charset('utf8mb4');

// Backward compatibility: make $conn available to scripts using require_once 'db.php'
$conn = $mysqli;
return $mysqli;
