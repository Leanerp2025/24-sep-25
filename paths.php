<?php
// Common path utilities for storing temporary video files on the Desktop
// Creates a per-session temp directory at: <Desktop>/VideoCaptureTemp/<session_id>

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

function vc_os_is_windows(): bool {
    return strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
}

function vc_get_desktop_dir(): string {
    $desktop = '';
    if (vc_os_is_windows()) {
        $profile = getenv('USERPROFILE');
        if (!$profile) {
            $drive = getenv('HOMEDRIVE') ?: '';
            $path  = getenv('HOMEPATH') ?: '';
            $profile = $drive . $path;
        }
        if ($profile) {
            $desktop = rtrim($profile, "\\/") . DIRECTORY_SEPARATOR . 'Desktop';
        }
    } else {
        $home = getenv('HOME') ?: '';
        if ($home) {
            $desktop = rtrim($home, "\\/") . DIRECTORY_SEPARATOR . 'Desktop';
        }
    }

    // If the detected desktop directory exists, use it
    if ($desktop && is_dir($desktop)) {
        return $desktop;
    }

    // Fallback: create a Desktop directory inside the project if not present
    $fallback = __DIR__ . DIRECTORY_SEPARATOR . 'Desktop';
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0777, true);
    }
    return $fallback;
}

function vc_get_desktop_temp_base(): string {
    $base = vc_get_desktop_dir() . DIRECTORY_SEPARATOR . 'VideoCaptureTemp';
    if (!is_dir($base)) {
        @mkdir($base, 0777, true);
    }
    return $base;
}

function vc_get_session_temp_dir(): string {
    $sid = session_id();
    $dir = vc_get_desktop_temp_base() . DIRECTORY_SEPARATOR . $sid;
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir;
}

function vc_store_session_temp_dir(): void {
    $dir = realpath(vc_get_session_temp_dir());
    $_SESSION['temp_video_path'] = $dir ?: vc_get_session_temp_dir();
}

function vc_is_path_in_dir(string $path, string $dir): bool {
    $rp = realpath($path);
    $rd = realpath($dir);
    if (!$rp || !$rd) return false;
    $rdNorm = rtrim($rd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return strpos($rp, $rdNorm) === 0;
}

function vc_delete_dir_recursive(string $dirPath): void {
    if (!is_dir($dirPath)) {
        return;
    }
    $items = glob(rtrim($dirPath, "\\/") . DIRECTORY_SEPARATOR . '*', GLOB_MARK) ?: [];
    foreach ($items as $item) {
        if (is_dir($item)) {
            vc_delete_dir_recursive($item);
        } else {
            @unlink($item);
        }
    }
    @rmdir($dirPath);
}
