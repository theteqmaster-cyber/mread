<?php
/**
 * pic_serve.php — Serves locally cached Pic Get visuals (PDF slides, iLearn images, Web diagrams)
 * for Cannai • mRead PC Web and LAN Mobile APK cleanly with zero hotlink failures.
 */

require_once __DIR__ . '/db.php';
require_once '/var/www/html/mobile_cloud_guard.php';

// Allow either authenticated Web session OR strict local LAN client (for mRead Android APK on LAN)
$isLan = isStrictLocalLanClient();
if (!$isLan) {
    require_once('/var/www/html/ci_guard.php');
}

$f = basename((string)($_GET['f'] ?? ''));
if ($f === '' || !preg_match('/^[a-zA-Z0-9._-]{6,120}$/', $f)) {
    http_response_code(400);
    exit('Invalid image key');
}

$path = MREAD_DATA_DIR . '/pic_cache/' . $f;
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Image not found');
}

$ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
$mimes = [
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
];
$mime = $mimes[$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($path));
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
exit;

