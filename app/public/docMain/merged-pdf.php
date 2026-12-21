<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$mergeId = strtolower(trim((string) ($_GET['id'] ?? '')));
$token = (string) ($_GET['token'] ?? '');
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $mergeId)
    || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
    http_response_code(404);
    exit('ไม่พบเอกสารหรือหมดอายุแล้ว');
}

$db = null;
$temporaryFile = null;
try {
    $db = Database::connect('docs');
    $stmt = sqlsrv_query(
        $db,
        'SELECT file_name,share_token_hash FROM dbo.DOCS_MERGED_PDF
         WHERE merge_id=? AND share_revoked_at IS NULL AND share_expires_at>SYSDATETIME()',
        [$mergeId]
    );
    if (!$stmt) throw new RuntimeException('Unable to verify merged PDF share link');
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo 'ไม่พบเอกสารหรือหมดอายุแล้ว';
        return;
    }
    sqlsrv_free_stmt($stmt);
    if (!hash_equals(strtolower(trim((string) $row['share_token_hash'])), hash('sha256', strtolower($token)))) {
        http_response_code(404);
        echo 'ไม่พบเอกสารหรือหมดอายุแล้ว';
        return;
    }

    $serviceToken = (string) (getenv('EIS_DOCS_PDF_MERGE_TOKEN') ?: '');
    if (strlen($serviceToken) < 32 || !function_exists('curl_init')) {
        throw new RuntimeException('PDF share service is not configured');
    }
    $base = rtrim((string) (getenv('JAVA_API_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
    $temporaryFile = tempnam(sys_get_temp_dir(), 'eis-merged-');
    if ($temporaryFile === false) throw new RuntimeException('Unable to allocate temporary PDF file');
    $output = fopen($temporaryFile, 'wb');
    if ($output === false) throw new RuntimeException('Unable to open temporary PDF file');
    $curl = curl_init($base . '/eis-docs/api/pdf/merge/file/' . rawurlencode($mergeId));
    curl_setopt_array($curl, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['X-EIS-DOCS-PDF-MERGE-TOKEN: ' . $serviceToken],
        CURLOPT_FILE => $output,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 180,
    ]);
    $success = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    fclose($output);
    if ($success === false || $status !== 200) {
        throw new RuntimeException('PDF retrieval failed: ' . ($curlError ?: 'HTTP ' . $status));
    }
    $size = filesize($temporaryFile);
    if ($size === false || $size < 5 || $size > 500 * 1024 * 1024) {
        throw new RuntimeException('Merged PDF size is invalid');
    }

    $fileName = trim((string) $row['file_name']);
    $fileName = preg_replace('/[\r\n\x00-\x1F]/u', '', $fileName) ?: 'merged-document.pdf';
    if (strtolower(substr($fileName, -4)) !== '.pdf') $fileName .= '.pdf';
    $fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName) ?: 'merged-document.pdf';
    header('Content-Type: application/pdf');
    header('Content-Length: ' . $size);
    header('Content-Disposition: inline; filename="' . str_replace('"', '', $fallbackName) . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
    readfile($temporaryFile);
} catch (Throwable $e) {
    error_log('Shared merged PDF could not be served: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo 'ไม่สามารถเปิดเอกสารได้ในขณะนี้';
} finally {
    if (is_string($temporaryFile) && is_file($temporaryFile)) unlink($temporaryFile);
    if ($db) sqlsrv_close($db);
}
