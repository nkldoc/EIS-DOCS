<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

header('Cache-Control: no-store, private');

function pdfApiReply(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function pdfApiAuthorizeDocument(string $docId): bool
{
    if ($docId === '' || strlen($docId) > 512) return false;

    $db = Database::connect('docs');
    try {
        $isAdmin = DocumentAccess::isAdministrator();
        $statement = sqlsrv_query(
            $db,
            'SELECT TOP 1 h.docs_id
             FROM dbo.DOCS_HDR h
             WHERE h.is_enabled=1 AND (h.pdf_doc_id=? OR h.file_path=?)
               AND (?=1 OR EXISTS (
                   SELECT 1 FROM dbo.DOCS_DTL d
                   WHERE d.docs_id=h.docs_id AND d.user_id=?
               ))',
            [$docId, $docId, $isAdmin ? 1 : 0, DocumentAccess::userId()]
        );
        if ($statement === false) throw new RuntimeException('ตรวจสอบสิทธิ์เอกสารไม่สำเร็จ');
        $row = sqlsrv_fetch_array($statement, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($statement);
        return (bool) $row;
    } finally {
        sqlsrv_close($db);
    }
}

function pdfApiForward(string $endpoint): never
{
    if (!function_exists('curl_init')) pdfApiReply(503, 'PHP server ยังไม่เปิด cURL');

    $base = rtrim((string) (getenv('JAVA_API_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
    $query = $_GET;
    unset($query['route']);
    $url = $base . '/eis-docs/api/pdf/' . $endpoint;
    if ($query) $url .= '?' . http_build_query($query);

    $curl = curl_init($url);
    if ($curl === false) pdfApiReply(503, 'เริ่มติดต่อ PDF service ไม่สำเร็จ');

    $requestHeaders = [];
    $responseHeaders = [];
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    $isMultipart = str_starts_with(strtolower($contentType), 'multipart/form-data');
    if (!$isMultipart && $contentType !== '') $requestHeaders[] = 'Content-Type: ' . $contentType;
    if (!empty($_SERVER['HTTP_ACCEPT'])) $requestHeaders[] = 'Accept: ' . $_SERVER['HTTP_ACCEPT'];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
            if (preg_match('/^(Content-Type|Content-Disposition|Cache-Control|X-Doc-Id|X-Saved-Pdf-Path|X-Saved-Json-Path):\s*(.+)\r?$/i', $line, $match)) {
                $responseHeaders[] = strtolower($match[1]) . ': ' . trim($match[2]);
            }
            return strlen($line);
        },
    ];

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $options[CURLOPT_POST] = true;
        if ($isMultipart) {
            $fields = $_POST;
            foreach ($_FILES as $name => $file) {
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                    pdfApiReply(400, 'ไฟล์อัปโหลดไม่ถูกต้อง');
                }
                $fields[$name] = new CURLFile(
                    (string) $file['tmp_name'],
                    (string) ($file['type'] ?? 'application/octet-stream'),
                    basename((string) ($file['name'] ?? 'upload'))
                );
            }
            $options[CURLOPT_POSTFIELDS] = $fields;
        } else {
            $body = file_get_contents('php://input');
            $options[CURLOPT_POSTFIELDS] = $body === false ? '' : $body;
        }
    }

    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($body === false || $status < 100) {
        error_log('PDF API proxy failed: ' . $error);
        pdfApiReply(502, 'ติดต่อ PDF service ไม่สำเร็จ');
    }

    if ($status >= 500) {
        $errorId = bin2hex(random_bytes(8));
        $upstream = json_decode($body, true);
        $detail = is_array($upstream) && is_string($upstream['message'] ?? null)
            ? $upstream['message'] : 'PDF service returned a non-JSON error';
        error_log('PDF API upstream error: ' . json_encode([
            'errorId' => $errorId, 'endpoint' => $endpoint, 'status' => $status,
            'message' => substr($detail, 0, 2000),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        header('X-Pdf-Error-Id: ' . $errorId);
        // Tomcat may return an HTML error page for failures outside its JSON handler.
        // Keep that page internal and provide a reference to the server log instead.
        if (!is_array($upstream) || !is_string($upstream['message'] ?? null)) {
            pdfApiReply($status, 'บริการ PDF ประมวลผลไม่สำเร็จ รหัสตรวจสอบ ' . $errorId);
        }
    }

    http_response_code($status);
    foreach ($responseHeaders as $header) {
        if (str_contains($header, ': ')) header($header, false);
    }
    echo $body;
    exit;
}

try {
    if (!Auth::check()) pdfApiReply(401, 'กรุณาเข้าสู่ระบบ');

    $route = strtolower(trim((string) ($_GET['route'] ?? ''), '/'));
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $endpoint = match ($route) {
        'fields' => 'fields',
        'view' => 'view',
        'generate' => 'generate',
        'uploadtemplate' => 'uploadTemplate',
        'edit' => 'edit',
        'deletepages' => 'deletePages',
        default => '',
    };
    if ($endpoint === '') pdfApiReply(404, 'ไม่พบ endpoint');

    if ($method === 'GET' && in_array($route, ['fields', 'view'], true)) {
        if (!pdfApiAuthorizeDocument(trim((string) ($_GET['docId'] ?? '')))) {
            pdfApiReply(403, 'ไม่พบเอกสารหรือคุณไม่มีสิทธิ์เข้าถึง');
        }
    } elseif ($method === 'POST' && in_array($route, ['generate', 'uploadtemplate', 'edit', 'deletepages'], true)) {
        $csrf = (string) ($_SESSION['app_csrf'] ?? '');
        $provided = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($csrf === '' || !safeCmp($csrf, $provided)) pdfApiReply(403, 'CSRF token ไม่ถูกต้อง');

        if ($route === 'generate') {
            $db = Database::connect('docs');
            try {
                $allowed = DocumentCreationAccess::allowed($db);
            } finally {
                sqlsrv_close($db);
            }
            if (!$allowed) pdfApiReply(403, 'ไม่มีสิทธิ์สร้างเอกสาร');
        } elseif (!DocumentAccess::isAdministrator() || Auth::impersonating()) {
            pdfApiReply(403, 'เฉพาะ admin ที่ไม่ได้สวมสิทธิ์เท่านั้น');
        }
    } else {
        header('Allow: GET, POST');
        pdfApiReply(405, 'Method ไม่ถูกต้อง');
    }

    session_write_close();
    pdfApiForward($endpoint);
} catch (Throwable $error) {
    error_log('PDF API authorization/proxy error: ' . $error->getMessage());
    pdfApiReply(503, 'ตรวจสอบสิทธิ์หรือเชื่อมต่อ PDF service ไม่สำเร็จ');
}
