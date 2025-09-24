<?php
// Script to create onedrive_links table for storing user's OneDrive links
require_once 'db.php';

echo "Creating onedrive_links table...\n";

try {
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
            INDEX idx_video_id (video_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";
    
    if ($conn->query($createTableQuery) === TRUE) {
        echo "onedrive_links table created successfully!\n";
    } else {
        echo "Error creating table: " . $conn->error . "\n";
    }
    
    // Check if table was created properly
    $result = $conn->query("DESCRIBE onedrive_links");
    if ($result) {
        echo "\nTable structure:\n";
        while ($row = $result->fetch_assoc()) {
            echo "- {$row['Field']}: {$row['Type']} {$row['Null']} {$row['Key']} {$row['Default']}\n";
        }
    }
    
    echo "\nDatabase table creation completed successfully!\n";
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

$conn->close();
?>
