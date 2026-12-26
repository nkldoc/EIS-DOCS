<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function mergeJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function mergeRequest(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024 + 1);
    if ($raw === false || strlen($raw) > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('คำขอมีขนาดใหญ่เกินกำหนด');
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new InvalidArgumentException('ข้อมูลคำขอไม่ถูกต้อง');
    return $data;
}

function mergeJavaRequest(string $path, array $payload): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP server ยังไม่เปิด cURL');
    $token = (string) (getenv('EIS_DOCS_PDF_MERGE_TOKEN') ?: '');
    if (strlen($token) < 32) {
        throw new RuntimeException('ยังไม่ได้ตั้งค่า EIS_DOCS_PDF_MERGE_TOKEN ให้กำหนดค่าเดียวกันใน IIS/PHP และ Tomcat แล้ว recycle บริการที่เกี่ยวข้อง');
    }
    $base = rtrim((string) (getenv('JAVA_API_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
    $curl = curl_init($base . '/eis-docs/api/pdf' . $path);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-EIS-DOCS-PDF-MERGE-TOKEN: ' . $token,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 180,
    ]);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($raw === false || $status === 0) throw new RuntimeException('ติดต่อ PDF merge service ไม่สำเร็จ: ' . $error);
    $result = json_decode((string) $raw, true);
    if ($status < 200 || $status >= 300 || !is_array($result) || empty($result['success'])) {
        $message = (string) ($result['message'] ?? 'PDF merge service ตอบกลับผิดพลาด');
        if ($status === 400 || $status === 409) throw new InvalidArgumentException($message);
        throw new RuntimeException($message);ไ
    }
    return $result;
}

function mergeJavaDelete(string $mergeId): void
{
    $token = (string) (getenv('EIS_DOCS_PDF_MERGE_TOKEN') ?: '');
    $base = rtrim((string) (getenv('JAVA_API_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
    $curl = curl_init($base . '/eis-docs/api/pdf/merge/file/' . rawurlencode($mergeId));
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_HTTPHEADER => ['X-EIS-DOCS-PDF-MERGE-TOKEN: ' . $token],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($raw === false || ($status !== 204 && $status !== 404)) {
        error_log('Unable to remove unregistered merged PDF ' . $mergeId . ': ' . ($error ?: 'HTTP ' . $status));
    }
}

function mergeSetAccess($db, int $setId): array
{
    $setStmt = sqlsrv_query(
        $db,
        'SELECT set_id,document_ids,set_name FROM dbo.DOCS_SET WHERE set_id=? AND (?=1 OR created_by=?)',
        [$setId, ...DocumentAccess::params()]
    );
    if (!$setStmt) throw new RuntimeException('ตรวจสอบชุดเอกสารไม่สำเร็จ');
    $set = sqlsrv_fetch_array($setStmt, SQLSRV_FETCH_ASSOC);
    if (!$set) {
        throw new DomainException('ไม่พบชุดเอกสารหรือไม่มีสิทธิ์ใช้งาน');
    }
    sqlsrv_free_stmt($setStmt);
    return $set;
}

function mergeSetSources($db, int $setId, ?array $set = null): array
{
    $set = $set ?? mergeSetAccess($db, $setId);
    $ids = json_decode((string) $set['document_ids'], true);
    if (!is_array($ids) || count($ids) < 1 || count($ids) > 200) {
        throw new RuntimeException('ชุดเอกสารไม่มีรายการที่นำมารวมได้');
    }
    $cleanIds = [];
    foreach ($ids as $id) {
        $validated = filter_var($id, FILTER_VALIDATE_INT);
        if ($validated === false || $validated < 1) throw new RuntimeException('เลขเอกสารในชุดไม่ถูกต้อง');
        $cleanIds[] = (int) $validated;
    }
    if (!$cleanIds || count(array_unique($cleanIds)) !== count($cleanIds)) {
        throw new RuntimeException('เลขเอกสารในชุดไม่ถูกต้องหรือซ้ำกัน');
    }
    $ids = $cleanIds;

    $idParams = implode(',', array_fill(0, count($ids), '?'));
    $stmt = sqlsrv_query(
        $db,
        "SELECT h.docs_id,h.doc_no,h.pdf_doc_id,h.file_path FROM dbo.DOCS_HDR h
         WHERE h.is_enabled=1 AND h.docs_id IN ($idParams)
           AND (?=1 OR EXISTS (SELECT 1 FROM dbo.DOCS_DTL d WHERE d.docs_id=h.docs_id AND d.wf_order=1 AND d.user_id=?))",
        [...$ids, ...DocumentAccess::params()]
    );
    if (!$stmt) throw new RuntimeException('ตรวจสอบสิทธิ์เอกสารในชุดไม่สำเร็จ');
    $sources = [];
    $seenPdfIds = [];
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $pdfDocId = trim((string) ($row['pdf_doc_id'] ?: $row['file_path']));
        if ($pdfDocId === '') continue;
        if (isset($seenPdfIds[$pdfDocId])) {
            sqlsrv_free_stmt($stmt);
            throw new RuntimeException('ชุดเอกสารมี PDF ต้นทางซ้ำกัน กรุณาปรับชุดก่อนรวม');
        }
        $seenPdfIds[$pdfDocId] = true;
        $sources[] = [
            'docId' => $pdfDocId,
            'docsId' => (int) $row['docs_id'],
            'docNo' => (string) $row['doc_no'],
        ];
    }
    sqlsrv_free_stmt($stmt);
    if (count($sources) !== count($ids)) {
        throw new DomainException('เอกสารบางรายการไม่มี PDF หรือไม่มีสิทธิ์เข้าถึง');
    }
    return [$set, $sources];
}

if (!Auth::check()) mergeJson(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบ'], 401);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
if ($method !== 'GET' && $method !== 'POST') mergeJson(['success' => false, 'message' => 'Method ไม่ถูกต้อง'], 405);
if ($method === 'POST' && (empty($_SESSION['app_csrf'])
    || !safeCmp((string) $_SESSION['app_csrf'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')))) {
    mergeJson(['success' => false, 'message' => 'CSRF token ไม่ถูกต้อง'], 403);
}

$createdFileId = null;
try {
    $db = Database::connect('docs');
    $data = $method === 'POST' ? mergeRequest() : $_GET;
    $action = (string) ($data['action'] ?? 'list');
    $setId = filter_var($data['set_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$setId || $setId < 1) throw new InvalidArgumentException('เลขชุดเอกสารไม่ถูกต้อง');

    if ($action === 'list') {
        $stmt = sqlsrv_query(
            $db,
            "SELECT m.merge_id,m.file_name,m.page_count,m.share_expires_at,m.share_revoked_at,
                    CONVERT(varchar(19),m.created_at,120) created_at
             FROM dbo.DOCS_MERGED_PDF m
             JOIN dbo.DOCS_SET s ON s.set_id=m.set_id
             WHERE m.set_id=? AND (?=1 OR s.created_by=?)
             ORDER BY m.created_at DESC",
            [$setId, ...DocumentAccess::params()]
        );
        if (!$stmt) throw new RuntimeException('โหลดรายการ PDF รวมไม่สำเร็จ');
        $merges = [];
        while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $row['merge_id'] = (string) $row['merge_id'];
            $row['page_count'] = (int) $row['page_count'];
            $row['share_expires_at'] = $row['share_expires_at'] instanceof DateTimeInterface
                ? $row['share_expires_at']->format('Y-m-d H:i:s')
                : (is_string($row['share_expires_at']) ? trim($row['share_expires_at']) : null);
            $row['share_revoked_at'] = $row['share_revoked_at'] instanceof DateTimeInterface
                ? $row['share_revoked_at']->format('Y-m-d H:i:s')
                : (is_string($row['share_revoked_at']) ? trim($row['share_revoked_at']) : null);
            $merges[] = $row;
        }
        sqlsrv_free_stmt($stmt);
        mergeJson(['success' => true, 'merges' => $merges]);
    }

    $set = mergeSetAccess($db, (int) $setId);
    if ($action === 'inspect') {
        [, $sources] = mergeSetSources($db, (int) $setId, $set);
        $sourceIds = array_column($sources, 'docId');
        $result = mergeJavaRequest('/merge/inspect', ['docIds' => $sourceIds]);
        $result['sources'] = array_map(static function (array $source) use ($sources): array {
            foreach ($sources as $item) {
                if ($item['docId'] === ($source['docId'] ?? null)) {
                    $source['docNo'] = $item['docNo'];
                    $source['docsId'] = $item['docsId'];
                    return $source;
                }
            }
            return $source;
        }, $result['sources'] ?? []);
        mergeJson($result);
    }

    if ($action === 'create') {
        [, $sources] = mergeSetSources($db, (int) $setId, $set);
        $sourceIds = array_column($sources, 'docId');
        $fileName = trim((string) ($data['file_name'] ?? ''));
        if ($fileName === '' || mb_strlen($fileName) > 250
            || preg_match('/[\\\\\/:*?"<>|\x00-\x1F]/u', $fileName)) {
            throw new InvalidArgumentException('กรุณาระบุชื่อไฟล์ที่ถูกต้อง');
        }
        if (strtolower(substr($fileName, -4)) !== '.pdf') $fileName .= '.pdf';
        if (mb_strlen($fileName) > 250) throw new InvalidArgumentException('ชื่อไฟล์ยาวเกินกำหนดเมื่อเพิ่มนามสกุล PDF');
        $pages = $data['pages'] ?? null;
        $bookmarks = $data['bookmarks'] ?? [];
        if (!is_array($pages) || !is_array($bookmarks)) throw new InvalidArgumentException('ข้อมูลหน้า PDF ไม่ถูกต้อง');
        $compositionJson = json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $bookmarksJson = json_encode($bookmarks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($compositionJson === false || $bookmarksJson === false) {
            throw new InvalidArgumentException('ข้อมูลหน้า PDF หรือ Bookmark มีอักขระที่ไม่รองรับ');
        }
        $mergeId = sprintf(
            '%s-%s-%s-%s-%s',
            bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)),
            bin2hex(random_bytes(2)), bin2hex(random_bytes(6))
        );
        $mergeId = strtolower($mergeId);
        $result = mergeJavaRequest('/merge/create', [
            'mergeId' => $mergeId,
            'fileName' => $fileName,
            'docIds' => $sourceIds,
            'pages' => $pages,
            'bookmarks' => $bookmarks,
        ]);
        $createdFileId = $mergeId;
        $token = bin2hex(random_bytes(32));
        $stmt = sqlsrv_query(
            $db,
            'INSERT dbo.DOCS_MERGED_PDF(merge_id,set_id,created_by,file_name,relative_path,page_count,composition_json,bookmarks_json,share_token_hash,share_expires_at)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, DATEADD(day,7,SYSDATETIME()))',
            [
                $mergeId, $setId, (string) Auth::user()['user_id'], $fileName, $mergeId . '.pdf',
                (int) ($result['pageCount'] ?? count($pages)),
                $compositionJson,
                $bookmarksJson,
                hash('sha256', $token),
            ]
        );
        if (!$stmt) throw new RuntimeException('บันทึกข้อมูล PDF รวมไม่สำเร็จ');
        $createdFileId = null;
        $link = appUrl('docMain/merged-pdf.php') . '?id=' . rawurlencode($mergeId) . '&token=' . rawurlencode($token);
        mergeJson(['success' => true, 'merge_id' => $mergeId, 'page_count' => (int) ($result['pageCount'] ?? count($pages)), 'share_url' => $link]);
    }

    if ($action === 'reissue' || $action === 'revoke') {
        $mergeId = strtolower(trim((string) ($data['merge_id'] ?? '')));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $mergeId)) {
            throw new InvalidArgumentException('รหัส PDF รวมไม่ถูกต้อง');
        }
        $scope = DocumentAccess::params();
        if ($action === 'revoke') {
            $sql = 'UPDATE m SET share_revoked_at=SYSDATETIME() FROM dbo.DOCS_MERGED_PDF m JOIN dbo.DOCS_SET s ON s.set_id=m.set_id WHERE m.merge_id=? AND m.set_id=? AND (?=1 OR s.created_by=?)';
            $params = [$mergeId, $setId, ...$scope];
        } else {
            $token = bin2hex(random_bytes(32));
            $sql = 'UPDATE m SET share_token_hash=?,share_expires_at=DATEADD(day,7,SYSDATETIME()),share_revoked_at=NULL FROM dbo.DOCS_MERGED_PDF m JOIN dbo.DOCS_SET s ON s.set_id=m.set_id WHERE m.merge_id=? AND m.set_id=? AND (?=1 OR s.created_by=?)';
            $params = [hash('sha256', $token), $mergeId, $setId, ...$scope];
        }
        $stmt = sqlsrv_query($db, $sql, $params);
        if (!$stmt) throw new RuntimeException('บันทึกสถานะลิงก์ PDF ไม่สำเร็จ');
        if (sqlsrv_rows_affected($stmt) !== 1) throw new DomainException('ไม่พบ PDF รวม หรือไม่มีสิทธิ์จัดการลิงก์');
        if ($action === 'revoke') mergeJson(['success' => true]);
        $link = appUrl('docMain/merged-pdf.php') . '?id=' . rawurlencode($mergeId) . '&token=' . rawurlencode($token);
        mergeJson(['success' => true, 'share_url' => $link]);
    }

    throw new InvalidArgumentException('คำสั่งไม่ถูกต้อง');
} catch (Throwable $e) {
    if ($createdFileId !== null) mergeJavaDelete($createdFileId);
    error_log('PDF merge request failed: ' . $e->getMessage());
    $status = $e instanceof InvalidArgumentException ? 400 : ($e instanceof DomainException ? 403 : 500);
    mergeJson(['success' => false, 'message' => $e->getMessage()], $status);
} finally {
    if (isset($db) && $db) sqlsrv_close($db);
}
