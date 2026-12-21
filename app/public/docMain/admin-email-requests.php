<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/src/bootstrap.php';
require_once dirname(__DIR__,2).'/src/ProfileEmail.php';
Auth::requireLogin();
header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-store, private');
try {AdminDocuments::requireAdmin();} catch(Throwable $e) {exit(htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8'));}
$_SESSION['app_csrf'] ??= bin2hex(random_bytes(32));
function emailRequestEscape($value): string {return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
$db=null;$rows=[];$message=(string)($_SESSION['email_reset_message']??'');unset($_SESSION['email_reset_message']);
try {
    $db=Database::connect('docs');
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if (!safeCmp($_SESSION['app_csrf'],(string)($_POST['csrf']??''))) {http_response_code(403);throw new RuntimeException('CSRF token ไม่ถูกต้อง');}
        $id=filter_var($_POST['request_id']??null,FILTER_VALIDATE_INT);
        if (!$id || $id<1) throw new InvalidArgumentException('คำขอไม่ถูกต้อง');
        ProfileEmail::approveReset($db,$id);
        $_SESSION['email_reset_message']='ปลดล็อกแล้ว ผู้ใช้สามารถแก้อีเมลได้หนึ่งครั้ง และต้องยืนยัน OTP ใหม่';
        header('Location: admin-email-requests.php',true,303);exit;
    }
    $s=sqlsrv_query($db,"SELECT TOP 100 r.request_id,r.user_id,r.original_email,r.status,CONVERT(varchar(19),r.requested_at,120) requested_at,CONVERT(varchar(19),r.approved_at,120) approved_at,u.c_full_name,u.c_user_name,a.c_full_name approved_name FROM dbo.DOCS_EMAIL_RESET_REQUEST r LEFT JOIN NMU_DATACENTER.dbo.dc_user u ON u.dc_user_id=r.user_id LEFT JOIN NMU_DATACENTER.dbo.dc_user a ON a.dc_user_id=r.approved_by ORDER BY CASE WHEN r.status='PENDING' THEN 0 ELSE 1 END,r.request_id DESC");
    if (!$s) throw new RuntimeException('โหลดคำขอไม่สำเร็จ กรุณาตรวจ migration ระบบล็อกอีเมล');
    while ($row=sqlsrv_fetch_array($s,SQLSRV_FETCH_ASSOC)) $rows[]=$row;sqlsrv_free_stmt($s);
} catch(Throwable $e) {$message=$e->getMessage();}
finally {if($db!==null)sqlsrv_close($db);}
?>
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>คำขอปลดล็อกอีเมล · EIS-DOCS</title><link rel="stylesheet" href="style.css"><style>body{padding:24px}main{max-width:1100px;margin:auto}.email-request-table{overflow:auto;background:white}table{border-collapse:collapse;width:100%}td,th{padding:14px;border-bottom:1px solid #ddd;text-align:left}small{display:block;color:#666}</style></head><body><main>
<a href="index.php">← กลับ EIS-DOCS</a><h1>คำขอปลดล็อกอีเมล</h1><p>ตรวจสอบเจ้าของบัญชีก่อนอนุมัติ ผู้ใช้จะเปลี่ยนอีเมลได้หนึ่งครั้ง แล้วต้องยืนยัน OTP ที่อีเมลใหม่</p><p role="status"><?=emailRequestEscape($message)?></p><p><a href="admin-email-requests.php" class="btn btn-subtle">รีเฟรชคำขอ</a></p>
<div class="email-request-table"><table><thead><tr><th>ผู้แจ้ง / อีเมลเดิม</th><th>เวลาที่แจ้ง</th><th>สถานะ</th><th>การดำเนินการ</th></tr></thead><tbody>
<?php foreach($rows as $row): ?><tr><td><?=emailRequestEscape($row['c_full_name']??'ไม่พบชื่อผู้ใช้')?><small><?=emailRequestEscape($row['c_user_name'])?> · ID <?=emailRequestEscape($row['user_id'])?></small><small><?=emailRequestEscape($row['original_email'])?></small></td><td><?=emailRequestEscape($row['requested_at'])?></td><td><?=emailRequestEscape(['PENDING'=>'รอปลดล็อก','APPROVED'=>'ปลดล็อกแล้ว รอเปลี่ยนอีเมล','CONSUMED'=>'เปลี่ยนอีเมลแล้ว','STALE'=>'ข้อมูลเปลี่ยนแล้ว'][$row['status']]??$row['status'])?><small><?=emailRequestEscape($row['approved_name'])?> <?=emailRequestEscape($row['approved_at'])?></small></td><td><?php if($row['status']==='PENDING'): ?><form method="post" class="email-approve-form"><input type="hidden" name="csrf" value="<?=emailRequestEscape($_SESSION['app_csrf'])?>"><input type="hidden" name="request_id" value="<?=emailRequestEscape($row['request_id'])?>"><button class="btn btn-primary">ปลดล็อกให้เปลี่ยนอีเมล</button></form><?php endif ?></td></tr><?php endforeach ?>
<?php if(!$rows): ?><tr><td colspan="4">ยังไม่มีคำขอปลดล็อกอีเมล</td></tr><?php endif ?></tbody></table></div></main>
<script>document.querySelectorAll('.email-approve-form').forEach(form=>form.addEventListener('submit',event=>{if(!confirm('ตรวจสอบเจ้าของบัญชีแล้ว และอนุญาตให้เปลี่ยนอีเมลหนึ่งครั้งหรือไม่?'))event.preventDefault();}));</script></body></html>
