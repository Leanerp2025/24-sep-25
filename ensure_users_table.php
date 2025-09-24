<?php
header('Content-Type: text/plain; charset=utf-8');

echo "Ensuring users table...\n";

// Get DB connection (returns mysqli and also exposes $conn)
$mysqli = require __DIR__ . '/db.php';
$conn = $mysqli instanceof mysqli ? $mysqli : (isset($conn) ? $conn : null);

if (!$conn) {
    http_response_code(500);
    die("Failed to obtain DB connection.\n");
}

// Create users table if it doesn't exist
$sql = "CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if (!$conn->query($sql)) {
    http_response_code(500);
    die("Error creating/ensuring users table: " . $conn->error . "\n");
}

echo "Users table is ready.\n";

// Optional: show table info
$res = $conn->query("SHOW COLUMNS FROM users");
if ($res) {
    echo "\nColumns:\n";
    while ($row = $res->fetch_assoc()) {
        echo "- {$row['Field']} {$row['Type']} NULL={$row['Null']} KEY={$row['Key']}\n";
    }
}

$conn->close();

echo "\nDone.\n";
