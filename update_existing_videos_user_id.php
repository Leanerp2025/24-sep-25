<?php
// Script to update existing videos with user_id (for migration)
session_start();
require_once 'db.php';

// Only allow logged in users to run this
if (!isset($_SESSION['loggedin']) || !isset($_SESSION['user_id'])) {
    echo "<h3>Please log in first to run this migration.</h3>";
    exit;
}

$currentUserId = $_SESSION['user_id'];
$confirm = isset($_GET['confirm']) ? $_GET['confirm'] : null;

echo "<h2>Updating existing videos with user_id...</h2>";

try {
    if (!$conn) {
        throw new Exception("Database connection failed");
    }
    
    // First, check if user_id column exists
    $result = $conn->query("SHOW COLUMNS FROM videos LIKE 'user_id'");
    if ($result->num_rows == 0) {
        echo "<p style='color: red;'>❌ user_id column does not exist. Please run add_user_id_to_videos.php first.</p>";
        exit;
    }
    
    // Count videos without user_id
    $result = $conn->query("SELECT COUNT(*) as count FROM videos WHERE user_id IS NULL");
    $row = $result->fetch_assoc();
    $videosWithoutUserId = $row['count'];
    
    echo "<p>Found {$videosWithoutUserId} videos without user_id.</p>";
    
    if ($videosWithoutUserId > 0) {
        echo "<p style='color: orange;'>⚠ Found {$videosWithoutUserId} videos without user_id.</p>";
        if ($confirm && (string)$confirm === (string)$currentUserId) {
            echo "<p style='color: orange;'>Proceeding with assignment of NULL user_id videos to user {$currentUserId} as requested.</p>";
            // For this migration, we'll assign all videos without user_id to the current logged-in user
            // In a real scenario, you might want more sophisticated logic
            
            $updateStmt = $conn->prepare("UPDATE videos SET user_id = ? WHERE user_id IS NULL");
            $updateStmt->bind_param("i", $currentUserId);
            
            if ($updateStmt->execute()) {
                $updatedRows = $updateStmt->affected_rows;
                echo "<p style='color: green;'>✓ Updated {$updatedRows} videos to be owned by user ID {$currentUserId}</p>";
            } else {
                echo "<p style='color: red;'>❌ Failed to update videos: " . $updateStmt->error . "</p>";
            }
            
            $updateStmt->close();
        } else {
            echo "<p style='color: red;'>❌ Update is DISABLED by default to prevent cross-account data merging.</p>";
            echo "<p>To intentionally run this migration for the current user, call this script with <code>?confirm={$currentUserId}</code>.</p>";
        }
    }
    
    // Show current video ownership
    $result = $conn->query("
        SELECT v.user_id, u.email, COUNT(*) as video_count 
        FROM videos v 
        LEFT JOIN users u ON v.user_id = u.id 
        GROUP BY v.user_id, u.email
    ");
    
    echo "<h3>Current video ownership:</h3>";
    echo "<table border='1' style='border-collapse: collapse;'>";
    echo "<tr><th>User ID</th><th>Email</th><th>Video Count</th></tr>";
    
    while ($row = $result->fetch_assoc()) {
        echo "<tr>";
        echo "<td>" . ($row['user_id'] ?? 'NULL') . "</td>";
        echo "<td>" . ($row['email'] ?? 'Unknown') . "</td>";
        echo "<td>" . $row['video_count'] . "</td>";
        echo "</tr>";
    }
    echo "</table>";
    
    echo "<p style='color: green;'><strong>Migration completed successfully!</strong></p>";
    echo "<p><a href='index.php'>← Back to Main Page</a></p>";
    
} catch (Exception $e) {
    echo "<p style='color: red;'>Error: " . $e->getMessage() . "</p>";
}

if ($conn) {
    $conn->close();
}
?>
