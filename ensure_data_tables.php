<?php
// Ensures required data tables exist with the columns your endpoints expect.
// Usage: open in browser http://localhost/demo-vc/ensure_data_tables.php
header('Content-Type: text/plain; charset=utf-8');

echo "Ensuring data tables...\n";

$mysqli = require __DIR__ . '/db.php';
$conn = $mysqli instanceof mysqli ? $mysqli : (isset($conn) ? $conn : null);
if (!$conn) {
    http_response_code(500);
    die("Failed to obtain DB connection.\n");
}

function exec_query($conn, $sql, $desc){
    if (@$conn->query($sql) === TRUE) {
        echo "OK: $desc\n";
    } else {
        echo "ERR: $desc -> " . $conn->error . "\n";
    }
}

// 1) Ensure videos table
$tbl = $conn->query("SHOW TABLES LIKE 'videos'");
if (!$tbl || $tbl->num_rows === 0) {
    exec_query($conn, "CREATE TABLE videos (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        user_id INT UNSIGNED NULL,
        video_path VARCHAR(500) NULL,
        file_size BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_videos_user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", "Create table videos");
} else {
    echo "Table videos exists\n";
}
// Ensure columns on videos
exec_query($conn, "ALTER TABLE videos ADD COLUMN IF NOT EXISTS video_path VARCHAR(500) NULL", "Ensure videos.video_path");
exec_query($conn, "ALTER TABLE videos ADD COLUMN IF NOT EXISTS file_size BIGINT UNSIGNED NULL", "Ensure videos.file_size");
exec_query($conn, "ALTER TABLE videos ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL", "Ensure videos.user_id");
exec_query($conn, "CREATE INDEX IF NOT EXISTS idx_videos_user_id ON videos(user_id)", "Ensure index videos.user_id");

// 2) Ensure video_details table
$tbl = $conn->query("SHOW TABLES LIKE 'video_details'");
if (!$tbl || $tbl->num_rows === 0) {
    exec_query($conn, "CREATE TABLE video_details (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        video_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NULL,
        id_fe INT(6) UNSIGNED NULL,
        operator VARCHAR(255) NULL,
        description TEXT NULL,
        va_nva_enva VARCHAR(10) NULL,
        activity_type VARCHAR(30) NOT NULL DEFAULT 'manual',
        start_time VARCHAR(50) NULL,
        end_time VARCHAR(50) NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_vd_video_id (video_id),
        INDEX idx_vd_user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", "Create table video_details");
} else {
    echo "Table video_details exists\n";
}
// Ensure columns on video_details
exec_query($conn, "ALTER TABLE video_details ADD COLUMN IF NOT EXISTS id_fe INT(6) UNSIGNED NULL AFTER id", "Ensure video_details.id_fe");
exec_query($conn, "ALTER TABLE video_details ADD COLUMN IF NOT EXISTS activity_type VARCHAR(30) NOT NULL DEFAULT 'manual'", "Ensure video_details.activity_type");
exec_query($conn, "ALTER TABLE video_details ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL AFTER video_id", "Ensure video_details.user_id");
exec_query($conn, "CREATE INDEX IF NOT EXISTS idx_vd_user_id ON video_details(user_id)", "Ensure index video_details.user_id");

// 3) Ensure possible_improvements table
$tbl = $conn->query("SHOW TABLES LIKE 'possible_improvements'");
if (!$tbl || $tbl->num_rows === 0) {
    exec_query($conn, "CREATE TABLE possible_improvements (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NULL,
        video_id INT UNSIGNED NOT NULL,
        video_detail_id INT UNSIGNED NOT NULL,
        cycle_number VARCHAR(50) NOT NULL,
        improvement TEXT NOT NULL,
        type_of_benefits VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_pi_user_id (user_id),
        INDEX idx_pi_video_id (video_id),
        INDEX idx_pi_video_detail_id (video_detail_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", "Create table possible_improvements");
} else {
    echo "Table possible_improvements exists\n";
}
// Ensure columns on possible_improvements
exec_query($conn, "ALTER TABLE possible_improvements ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL AFTER id", "Ensure possible_improvements.user_id");

// Optional: Add foreign keys (best effort)
@exec_query($conn, "ALTER TABLE videos ADD CONSTRAINT fk_videos_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL", "FK videos.user_id -> users.id");
@exec_query($conn, "ALTER TABLE video_details ADD CONSTRAINT fk_vd_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL", "FK video_details.user_id -> users.id");
@exec_query($conn, "ALTER TABLE video_details ADD CONSTRAINT fk_vd_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE", "FK video_details.video_id -> videos.id");
@exec_query($conn, "ALTER TABLE possible_improvements ADD CONSTRAINT fk_pi_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL", "FK possible_improvements.user_id -> users.id");
@exec_query($conn, "ALTER TABLE possible_improvements ADD CONSTRAINT fk_pi_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE", "FK possible_improvements.video_id -> videos.id");
@exec_query($conn, "ALTER TABLE possible_improvements ADD CONSTRAINT fk_pi_video_detail_id FOREIGN KEY (video_detail_id) REFERENCES video_details(id) ON DELETE CASCADE", "FK possible_improvements.video_detail_id -> video_details.id");

echo "\nDone.\n";
$conn->close();
