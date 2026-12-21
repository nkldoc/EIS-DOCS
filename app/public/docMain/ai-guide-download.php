<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
Auth::requireLogin();

$file = dirname(__DIR__, 3) . '/docs/manual-production/คู่มือใช้งาน AI EIS-DOCS.docx';
if (!is_file($file) || !is_readable($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('ไม่พบไฟล์คู่มือ AI');
}

$name = 'คู่มือใช้งาน AI EIS-DOCS.docx';
$asciiName = 'AI-Manual-EIS-DOCS.docx';
$size = filesize($file);

header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . $size);

$handle = fopen($file, 'rb');
if ($handle === false) {
    http_response_code(500);
    exit('เปิดไฟล์คู่มือไม่สำเร็จ');
}
while (!feof($handle)) {
    echo fread($handle, 1024 * 1024);
    if (function_exists('flush')) {
        flush();
    }
}
fclose($handle);
