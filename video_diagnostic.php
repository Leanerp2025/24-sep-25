<?php
// A diagnostic script to check the downloaded video file
session_start();

// Enable error display
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

echo "<html><head><title>Video Diagnostic</title><style>body{font-family:sans-serif;margin:20px;} .success{color:green;} .error{color:red;} pre{background:#f5f5f5;padding:10px;overflow:auto;}</style></head><body>";
echo "<h1>Video Download Diagnostic</h1>";

// Check login status
if (!isset($_SESSION['loggedin'])) {
    echo "<p class='error'>❌ Not logged in!</p>";
    echo "</body></html>";
    exit;
} else {
    echo "<p class='success'>✅ Logged in as: " . htmlspecialchars($_SESSION['email'] ?? 'unknown') . "</p>";
}

// Get file path
$filePath = isset($_GET['file']) ? $_GET['file'] : '';
if (!$filePath) {
    echo "<p class='error'>❌ No file specified. Please provide ?file= parameter.</p>";
    echo "</body></html>";
    exit;
} else {
    echo "<p>Checking file: <code>" . htmlspecialchars($filePath) . "</code></p>";
}

// Check if temp dir exists
$tempDir = 'temp/' . session_id();
$realTempDir = realpath($tempDir);
if (!$realTempDir) {
    echo "<p class='error'>❌ Temp directory doesn't exist: $tempDir</p>";
} else {
    echo "<p class='success'>✅ Temp directory exists: $realTempDir</p>";
    
    // Check permissions
    if (is_readable($realTempDir)) {
        echo "<p class='success'>✅ Temp directory is readable</p>";
    } else {
        echo "<p class='error'>❌ Temp directory is not readable</p>";
    }
    if (is_writable($realTempDir)) {
        echo "<p class='success'>✅ Temp directory is writable</p>";
    } else {
        echo "<p class='error'>❌ Temp directory is not writable</p>";
    }
}

// Check if file exists
$realFilePath = realpath($filePath);
if (!$realFilePath) {
    echo "<p class='error'>❌ File doesn't exist or path is invalid: $filePath</p>";
    
    // List available files in temp dir
    if ($realTempDir && is_dir($realTempDir)) {
        echo "<h2>Files in temp directory:</h2><ul>";
        $files = scandir($realTempDir);
        if (count($files) <= 2) { // . and ..
            echo "<li>No files found</li>";
        } else {
            foreach ($files as $file) {
                if ($file !== '.' && $file !== '..') {
                    $fullPath = $realTempDir . DIRECTORY_SEPARATOR . $file;
                    echo "<li>" . htmlspecialchars($file) . " (" . filesize($fullPath) . " bytes)</li>";
                }
            }
        }
        echo "</ul>";
    }
} else {
    echo "<p class='success'>✅ File exists: $realFilePath</p>";
    
    // Check if path is within temp directory (security check)
    if (strpos($realFilePath, $realTempDir) !== 0) {
        echo "<p class='error'>❌ Security warning: File is not within temp directory!</p>";
    } else {
        echo "<p class='success'>✅ File is within temp directory</p>";
    }
    
    // Check file permissions
    if (is_readable($realFilePath)) {
        echo "<p class='success'>✅ File is readable</p>";
    } else {
        echo "<p class='error'>❌ File is not readable</p>";
    }
    
    // Check file size
    $fileSize = filesize($realFilePath);
    if ($fileSize) {
        echo "<p class='success'>✅ File size: $fileSize bytes</p>";
    } else {
        echo "<p class='error'>❌ File is empty (0 bytes)</p>";
    }
    
    // Check file type
    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($fileInfo, $realFilePath);
    finfo_close($fileInfo);
    if (strpos($mimeType, 'video/') === 0) {
        echo "<p class='success'>✅ File is recognized as video: $mimeType</p>";
    } else {
        echo "<p class='error'>❌ File is not recognized as video. MIME type: $mimeType</p>";
        
        // Show first 100 bytes to check for HTML or text content
        $content = file_get_contents($realFilePath, false, null, 0, 100);
        echo "<p>First 100 bytes of file:</p>";
        echo "<pre>" . htmlspecialchars($content) . "</pre>";
    }
    
    // Test direct play link
    echo "<h2>Test Direct Play</h2>";
    echo "<video controls width='400' src='serve_video_improved.php?file=" . urlencode($filePath) . "'></video>";
}

echo "<h2>Debugging Info</h2>";
echo "<pre>";
echo "PHP Version: " . phpversion() . "\n";
echo "Session ID: " . session_id() . "\n";
echo "User Agent: " . htmlspecialchars($_SERVER['HTTP_USER_AGENT']) . "\n";
echo "</pre>";

echo "</body></html>";

