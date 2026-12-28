<?php
/**
 * download_apk.php — Local Wi-Fi Direct OTA Installer Endpoint for Cannai • mRead Android APK.
 */

$apkPath = __DIR__ . '/mread.apk';
if (!is_file($apkPath)) {
    $fallback = '/var/www/html/mread_flutter/build/app/outputs/flutter-apk/app-release.apk';
    if (is_file($fallback)) {
        $apkPath = $fallback;
    }
}

if (!is_file($apkPath)) {
    http_response_code(404);
    header('Content-Type: text/plain');
    echo "mRead APK is still compiling or not found.";
    exit;
}

$size = filesize($apkPath);
header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="mRead-Mobile.apk"');
header('Content-Length: ' . $size);
header('Cache-Control: no-store, no-cache, must-revalidate');
readfile($apkPath);
exit;

