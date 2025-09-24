<?php
session_start();
header('Content-Type: text/plain; charset=utf-8');

try {
    $conn = require __DIR__ . '/db.php';
    if (!$conn) {
        http_response_code(500);
        echo "DB connection failed\n";
        exit;
    }

    $messages = [];

    // Check table exists
    $tbl = $conn->query("SHOW TABLES LIKE 'organizations'");
    if (!$tbl || $tbl->num_rows === 0) {
        echo "Table 'organizations' not found.\n";
        exit;
    }

    // Ensure user_id column
    $col = $conn->query("SHOW COLUMNS FROM organizations LIKE 'user_id'");
    if (!$col || $col->num_rows === 0) {
        if ($conn->query("ALTER TABLE organizations ADD COLUMN user_id INT UNSIGNED NULL AFTER id") === TRUE) {
            $messages[] = "Added column user_id";
        } else {
            $messages[] = "Failed adding column user_id: " . $conn->error;
        }
    } else {
        $messages[] = "Column user_id already exists";
    }

    // Ensure index
    $idx = $conn->query("SHOW INDEX FROM organizations WHERE Key_name = 'idx_org_user_id'");
    if (!$idx || $idx->num_rows === 0) {
        if (@$conn->query("ALTER TABLE organizations ADD INDEX idx_org_user_id (user_id)") === TRUE) {
            $messages[] = "Added index idx_org_user_id";
        } else {
            $messages[] = "Failed adding index idx_org_user_id: " . $conn->error;
        }
    } else {
        $messages[] = "Index idx_org_user_id already exists";
    }

    // Ensure foreign key (skip if exists)
    $fk = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
                        WHERE CONSTRAINT_SCHEMA = DATABASE()
                          AND TABLE_NAME = 'organizations'
                          AND CONSTRAINT_NAME = 'fk_org_user_id'");
    if (!$fk || $fk->num_rows === 0) {
        if (@$conn->query("ALTER TABLE organizations ADD CONSTRAINT fk_org_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL") === TRUE) {
            $messages[] = "Added foreign key fk_org_user_id";
        } else {
            $messages[] = "Failed adding foreign key fk_org_user_id: " . $conn->error;
        }
    } else {
        $messages[] = "Foreign key fk_org_user_id already exists";
    }

    echo implode("\n", $messages) . "\nDone.\n";

} catch (Throwable $e) {
    http_response_code(500);
    echo "Exception: " . $e->getMessage() . "\n";
}
