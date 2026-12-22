<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!Auth::check()) {http_response_code(401);echo json_encode(['success'=>false,'message'=>'กรุณาเข้าสู่ระบบ']);exit;}

function deleteDocumentSetMergedPdf(string $mergeId): void
{
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $mergeId)) {
        throw new RuntimeException('รหัส PDF ที่รวมไว้ไม่ถูกต้อง');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP server ยังไม่เปิด cURL');
    }
    $token = (string) (getenv('EIS_DOCS_PDF_MERGE_TOKEN') ?: '');
    if (strlen($token) < 32) {
        throw new RuntimeException('ยังไม่ได้ตั้งค่า EIS_DOCS_PDF_MERGE_TOKEN จึงลบไฟล์ PDF ที่รวมไว้ไม่ได้');
    }

    $base = rtrim((string) (getenv('JAVA_API_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
    $curl = curl_init($base . '/eis-docs/api/pdf/merge/file/' . rawurlencode($mergeId));
    if ($curl === false) {
        throw new RuntimeException('เริ่มคำขอลบไฟล์ PDF ที่รวมไว้ไม่สำเร็จ');
    }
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
    if ($raw === false || $status !== 204) {
        throw new RuntimeException('ลบไฟล์ PDF ที่รวมไว้ไม่สำเร็จ: ' . ($error ?: 'HTTP ' . $status));
    }
}

function deleteDocumentSet($db, int $setId): void
{
    $scope = DocumentAccess::params();
    if (!sqlsrv_begin_transaction($db)) {
        throw new RuntimeException('เริ่มลบชุดเอกสารไม่สำเร็จ');
    }
    try {
        $setStmt = sqlsrv_query(
            $db,
            'SELECT set_id FROM dbo.DOCS_SET WITH (UPDLOCK,HOLDLOCK)
             WHERE set_id=? AND (?=1 OR created_by=?)',
            [$setId, ...$scope]
        );
        if (!$setStmt) throw new RuntimeException('ตรวจสอบชุดเอกสารไม่สำเร็จ');
        $set = sqlsrv_fetch_array($setStmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($setStmt);
        if (!$set) throw new DomainException('ไม่พบชุดเอกสารหรือไม่มีสิทธิ์ลบ');

        $mergeStmt = sqlsrv_query(
            $db,
            'SELECT CONVERT(varchar(36),merge_id) merge_id
             FROM dbo.DOCS_MERGED_PDF WITH (UPDLOCK,HOLDLOCK) WHERE set_id=?',
            [$setId]
        );
        if (!$mergeStmt) throw new RuntimeException('โหลดรายการ PDF ที่รวมไว้ไม่สำเร็จ');
        $mergeIds = [];
        while ($row = sqlsrv_fetch_array($mergeStmt, SQLSRV_FETCH_ASSOC)) {
            $mergeIds[] = (string) $row['merge_id'];
        }
        sqlsrv_free_stmt($mergeStmt);

        if (!sqlsrv_commit($db)) throw new RuntimeException('ยืนยันการตรวจสอบชุดเอกสารไม่สำเร็จ');
    } catch (Throwable $e) {
        sqlsrv_rollback($db);
        throw $e;
    }

    foreach ($mergeIds as $mergeId) {
        try {
            deleteDocumentSetMergedPdf($mergeId);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'ลบ PDF ได้ไม่ครบ ชุดเอกสารยังอยู่ กรุณาลองลบรายการนี้อีกครั้ง: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    if (!sqlsrv_begin_transaction($db)) {
        throw new RuntimeException('เริ่มยืนยันการลบชุดเอกสารไม่สำเร็จ');
    }
    try {
        $setStmt = sqlsrv_query(
            $db,
            'SELECT set_id FROM dbo.DOCS_SET WITH (UPDLOCK,HOLDLOCK)
             WHERE set_id=? AND (?=1 OR created_by=?)',
            [$setId, ...$scope]
        );
        if (!$setStmt) throw new RuntimeException('ตรวจสอบชุดเอกสารก่อนลบไม่สำเร็จ');
        $set = sqlsrv_fetch_array($setStmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($setStmt);
        if (!$set) throw new DomainException('ไม่พบชุดเอกสารหรือไม่มีสิทธิ์ลบ');

        $stmt = sqlsrv_query($db, 'DELETE dbo.DOCS_MERGED_PDF WHERE set_id=?', [$setId]);
        if (!$stmt) throw new RuntimeException('ลบข้อมูล PDF ที่รวมไว้ไม่สำเร็จ');
        sqlsrv_free_stmt($stmt);

        $stmt = sqlsrv_query(
            $db,
            'DELETE dbo.DOCS_SET WHERE set_id=? AND (?=1 OR created_by=?)',
            [$setId, ...$scope]
        );
        if (!$stmt) throw new RuntimeException('ลบชุดเอกสารไม่สำเร็จ');
        $deleted = sqlsrv_rows_affected($stmt);
        sqlsrv_free_stmt($stmt);
        if ($deleted !== 1) throw new DomainException('ไม่พบชุดเอกสารหรือไม่มีสิทธิ์ลบ');

        if (!sqlsrv_commit($db)) throw new RuntimeException('ยืนยันการลบชุดเอกสารไม่สำเร็จ');
    } catch (Throwable $e) {
        sqlsrv_rollback($db);
        throw $e;
    }
}

try {
    $db=Database::connect('docs');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!safeCmp((string)($_SESSION['app_csrf']??''),(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'')) || empty($_SESSION['app_csrf'])) throw new RuntimeException('กรุณาเข้าสู่ระบบใหม่');
        $data=json_decode(file_get_contents('php://input'),true);
        if (!is_array($data)) throw new InvalidArgumentException('ข้อมูลคำขอไม่ถูกต้อง');
        if (($data['action'] ?? '') === 'delete') {
            $setId = filter_var($data['set_id'] ?? null, FILTER_VALIDATE_INT);
            if ($setId === false || $setId < 1) throw new InvalidArgumentException('เลขชุดเอกสารไม่ถูกต้อง');
            deleteDocumentSet($db, (int) $setId);
            echo json_encode(['success'=>true,'set_id'=>(int)$setId], JSON_UNESCAPED_UNICODE);
            sqlsrv_close($db);
            exit;
        }
        $name=trim((string)($data['name']??''));
        $raw=$data['ids']??[];
        if ($name==='' || mb_strlen($name)>250 || !is_array($raw) || count($raw)<1 || count($raw)>200) throw new RuntimeException('ระบุชื่อชุดและเลือกเอกสาร 1–200 รายการ');
        $ids=[];
        foreach($raw as $id){if(!filter_var($id,FILTER_VALIDATE_INT) || (int)$id<1)throw new RuntimeException('เลขเอกสารไม่ถูกต้อง');$ids[]=(int)$id;}
        $ids=array_values(array_unique($ids));
        $check=sqlsrv_query($db,'SELECT COUNT(*) n FROM dbo.DOCS_HDR h WHERE h.is_enabled=1 AND docs_id IN ('.implode(',',array_fill(0,count($ids),'?')).') AND (?=1 OR EXISTS (SELECT 1 FROM dbo.DOCS_DTL d WHERE d.docs_id=h.docs_id AND d.wf_order=1 AND d.user_id=?))',[...$ids,...DocumentAccess::params()]);
        if(!$check || (int)sqlsrv_fetch_array($check,SQLSRV_FETCH_ASSOC)['n']!==count($ids))throw new RuntimeException('เอกสารบางรายการไม่พบแล้ว กรุณาโหลดข้อมูลใหม่');
        $ap=null;
        $apId=$data['ap_id']??null;
        if($apId!==null && $apId!=='') {
            if(!ctype_digit((string)$apId))throw new RuntimeException('เลขตรวจรับไม่ถูกต้อง');
            $erpDb = null;
            $apStmt = null;
            try {
                $erpDb = Database::connect('erp');
            } catch (Throwable $e) {
                throw new RuntimeException(
                    'เชื่อมต่อฐานข้อมูลตรวจรับไม่สำเร็จ กรุณาตรวจ DB_ERP และสิทธิ์ของ IIS App Pool บนเครื่อง Production',
                    0,
                    $e
                );
            }
            $apSql=<<<'SQL'
SELECT h.sp_check_period_hdr_id,h.c_code,n.c_name,h.f_total_add_vat_amt amount,c.c_code contract_code
FROM dbo.sp_check_period_hdr h
LEFT JOIN dbo.sp_tor_contract c ON c.sp_tor_contract_id=h.sp_tor_contract_id
OUTER APPLY (SELECT STUFF((SELECT N' / '+CONVERT(nvarchar(max),d.c_name)
 FROM dbo.sp_check_period_dtl d WHERE d.sp_check_period_hdr_id=h.sp_check_period_hdr_id
 ORDER BY d.sp_check_period_dtl_id FOR XML PATH(''),TYPE).value('.','nvarchar(max)'),1,3,N'') c_name) n
WHERE h.sp_check_period_hdr_id=? AND (?=1 OR h.dc_user_create_id=?)
SQL;
            try {
                $apStmt = sqlsrv_query($erpDb, $apSql, [$apId, ...DocumentAccess::params()]);
                if (!$apStmt) {
                    error_log('AP verification query failed: ' . json_encode(sqlsrv_errors(), JSON_UNESCAPED_UNICODE));
                    throw new RuntimeException('ตรวจสอบเลขตรวจรับไม่สำเร็จ กรุณาตรวจ DB_ERP และสิทธิ์อ่านข้อมูลตรวจรับ');
                }
                $ap = sqlsrv_fetch_array($apStmt, SQLSRV_FETCH_ASSOC);
                if (!$ap) throw new RuntimeException('ไม่พบเลขตรวจรับที่เลือก หรือบัญชีนี้ไม่มีสิทธิ์เข้าถึง');
            } finally {
                if ($apStmt) sqlsrv_free_stmt($apStmt);
                sqlsrv_close($erpDb);
            }
        }
        $stmt=sqlsrv_query($db,'INSERT dbo.DOCS_SET(set_name,document_ids,created_by,ap_id,ap_code,ap_name,ap_amount,contract_code) VALUES (?,?,?,?,?,?,?,?)',[$name,json_encode($ids),(string)Auth::user()['user_id'],$ap['sp_check_period_hdr_id']??null,$ap['c_code']??null,$ap['c_name']??null,$ap['amount']??null,$ap['contract_code']??null]);
        if(!$stmt)throw new RuntimeException('บันทึกชุดเอกสารไม่สำเร็จ');
    }
    $stmt=sqlsrv_query($db,'SELECT set_id,set_name,document_ids,ap_code,ap_name,ap_amount,contract_code,CONVERT(varchar(19),created_at,120) created_at FROM dbo.DOCS_SET WHERE (?=1 OR created_by=?) ORDER BY set_id DESC',DocumentAccess::params());
    if(!$stmt)throw new RuntimeException('โหลดชุดเอกสารไม่สำเร็จ');
    $sets=[];while($row=sqlsrv_fetch_array($stmt,SQLSRV_FETCH_ASSOC)){$row['ids']=json_decode($row['document_ids'],true);unset($row['document_ids']);$sets[]=$row;}
    echo json_encode(['success'=>true,'sets'=>$sets],JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){http_response_code(400);echo json_encode(['success'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
