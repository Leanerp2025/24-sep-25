<?php
// Web-accessible script to create onedrive_links table
session_start();
require_once 'db.php';

// Check if user is logged in (optional security check)
if (!isset($_SESSION['loggedin'])) {
    echo "<h3>Please log in first to run database operations.</h3>";
    exit;
}

echo "<h2>Creating onedrive_links table...</h2>";

try {
    if (!$conn) {
        throw new Exception("Database connection failed");
    }
    
    // Create onedrive_links table
    $createTableQuery = "
        CREATE TABLE IF NOT EXISTS onedrive_links (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            video_id INT UNSIGNED NULL,
            onedrive_url TEXT NOT NULL,
            embed_code TEXT NULL,
            video_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_user_id (user_id),
            INDEX idx_video_id (video_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";
    
    if ($conn->query($createTableQuery) === TRUE) {
        echo "<p style='color: green;'>✓ onedrive_links table created successfully!</p>";
    } else {
        echo "<p style='color: red;'>Error creating table: " . $conn->error . "</p>";
    }
    
    // Check if table was created properly
    $result = $conn->query("DESCRIBE onedrive_links");
    if ($result) {
        echo "<h3>Table structure:</h3>";
        echo "<table border='1' style='border-collapse: collapse;'>";
        echo "<tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th></tr>";
        while ($row = $result->fetch_assoc()) {
            echo "<tr>";
            echo "<td>{$row['Field']}</td>";
            echo "<td>{$row['Type']}</td>";
            echo "<td>{$row['Null']}</td>";
            echo "<td>{$row['Key']}</td>";
            echo "<td>" . ($row['Default'] ?? 'NULL') . "</td>";
            echo "</tr>";
        }
        echo "</table>";
    }
    
    echo "<p style='color: green;'><strong>Database table creation completed successfully!</strong></p>";
    echo "<p><a href='index.php'>← Back to Main Page</a></p>";
    
} catch (Exception $e) {
    echo "<p style='color: red;'>Error: " . $e->getMessage() . "</p>";
}

if ($conn) {
    $conn->close();
}
?>
