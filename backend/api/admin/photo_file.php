<?php

declare(strict_types=1);

// A removed photo's kept copy (RemovedPhotos), for Back office › Photos › Removed only: a signed link,
// valid 10 minutes, and a signed-in admin. Never cached anywhere but this browser tab's memory.

admin_require_login();

$id  = (int) ($_GET['id'] ?? 0);
$v   = (string) ($_GET['v'] ?? '');
$exp = (int) ($_GET['exp'] ?? 0);
$sig = (string) ($_GET['sig'] ?? '');
if ($id <= 0 || !RemovedPhotos::validSignature($id, $v, $exp, $sig)) {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo 'This link has expired. Reload the Removed tab.';
    exit;
}
$file = RemovedPhotos::bytes($id, $v);
if ($file === null) {
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'No kept copy of this photo.';
    exit;
}
[$bytes, $type] = $file;
header('Content-Type: ' . $type);
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
echo $bytes;
