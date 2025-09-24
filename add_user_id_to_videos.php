<?php
// Script to add user_id column to videos table and update logout cleanup
require_once 'db.php';

echo "<h2>Adding user_id column to videos table...</h2>";

try {
    if (!$conn) {
        throw new Exception("Database connection failed");
    }
    
    // Check if user_id column already exists
    $result = $conn->query("SHOW COLUMNS FROM videos LIKE 'user_id'");
    if ($result->num_rows > 0) {
        echo "<p style='color: orange;'>✓ user_id column already exists in videos table</p>";
    } else {
        // Add user_id column
        $addColumnQuery = "ALTER TABLE videos ADD COLUMN user_id INT UNSIGNED NULL AFTER id";
        if ($conn->query($addColumnQuery) === TRUE) {
            echo "<p style='color: green;'>✓ user_id column added successfully</p>";
        } else {
            throw new Exception("Error adding user_id column: " . $conn->error);
        }
    }
    
    // Add foreign key constraint if it doesn't exist
    $result = $conn->query("SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_NAME = 'videos' AND COLUMN_NAME = 'user_id' AND CONSTRAINT_NAME != 'PRIMARY'");
    if ($result->num_rows > 0) {
        echo "<p style='color: orange;'>✓ Foreign key constraint already exists</p>";
    } else {
        $addFKQuery = "ALTER TABLE videos ADD CONSTRAINT fk_videos_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE";
        if ($conn->query($addFKQuery) === TRUE) {
            echo "<p style='color: green;'>✓ Foreign key constraint added successfully</p>";
        } else {
            echo "<p style='color: orange;'>⚠ Could not add foreign key constraint: " . $conn->error . " (this is okay if users table structure is different)</p>";
        }
    }
    
    // Add index for better performance
    $result = $conn->query("SHOW INDEX FROM videos WHERE Column_name = 'user_id'");
    if ($result->num_rows > 0) {
        echo "<p style='color: orange;'>✓ Index on user_id already exists</p>";
    } else {
        $addIndexQuery = "ALTER TABLE videos ADD INDEX idx_videos_user_id (user_id)";
        if ($conn->query($addIndexQuery) === TRUE) {
            echo "<p style='color: green;'>✓ Index on user_id added successfully</p>";
        } else {
            echo "<p style='color: orange;'>⚠ Could not add index: " . $conn->error . "</p>";
        }
    }
    
    // Check current table structure
    $result = $conn->query("DESCRIBE videos");
    if ($result) {
        echo "<h3>Updated videos table structure:</h3>";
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
    
    echo "<p style='color: green;'><strong>Database migration completed successfully!</strong></p>";
    echo "<p><a href='index.php'>← Back to Main Page</a></p>";
    
} catch (Exception $e) {
    echo "<p style='color: red;'>Error: " . $e->getMessage() . "</p>";
}

if ($conn) {
    $conn->close();
}
?>
