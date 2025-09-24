<?php
session_start();
header('Content-Type: text/plain; charset=utf-8');

try {
    $conn = require __DIR__ . '/db.php';
    if (!$conn) {
        echo "DB connection failed\n";
        exit;
    }

    $messages = [];

    // Ensure table exists
    $tbl = $conn->query("SHOW TABLES LIKE 'videos'");
    if (!$tbl || $tbl->num_rows === 0) {
        echo "Table 'videos' not found.\n";
        exit;
    }

    // Ensure video_path column
    $col = $conn->query("SHOW COLUMNS FROM videos LIKE 'video_path'");
    if (!$col || $col->num_rows === 0) {
        if (@$conn->query("ALTER TABLE videos ADD COLUMN video_path VARCHAR(255) NULL AFTER name") === TRUE) {
            $messages[] = "Added column videos.video_path";
        } else {
            $messages[] = "Failed adding videos.video_path: " . $conn->error;
        }
    } else {
        $messages[] = "Column videos.video_path already exists";
    }

    // Ensure file_size column
    $col = $conn->query("SHOW COLUMNS FROM videos LIKE 'file_size'");
    if (!$col || $col->num_rows === 0) {
        if (@$conn->query("ALTER TABLE videos ADD COLUMN file_size BIGINT UNSIGNED NULL AFTER video_path") === TRUE) {
            $messages[] = "Added column videos.file_size";
        } else {
            $messages[] = "Failed adding videos.file_size: " . $conn->error;
        }
    } else {
        $messages[] = "Column videos.file_size already exists";
    }

    // Ensure onedrive_embed_code column
    $col = $conn->query("SHOW COLUMNS FROM videos LIKE 'onedrive_embed_code'");
    if (!$col || $col->num_rows === 0) {
        if (@$conn->query("ALTER TABLE videos ADD COLUMN onedrive_embed_code TEXT NULL AFTER file_size") === TRUE) {
            $messages[] = "Added column videos.onedrive_embed_code";
        } else {
            $messages[] = "Failed adding videos.onedrive_embed_code: " . $conn->error;
        }
    } else {
        $messages[] = "Column videos.onedrive_embed_code already exists";
    }

    echo implode("\n", $messages) . "\nDone.\n";

} catch (Throwable $e) {
    http_response_code(500);
    echo "Exception: " . $e->getMessage() . "\n";
}
