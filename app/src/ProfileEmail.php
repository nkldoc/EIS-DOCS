<?php
declare(strict_types=1);
require_once __DIR__.'/ProfileContext.php';

final class ProfileEmail
{
    private static function query($db, string $sql, array $params = [])
    {
        $s = sqlsrv_query($db, $sql, $params);
        if (!$s) throw new RuntimeException('ระบบล็อกอีเมลยังไม่พร้อม กรุณาตรวจ migration 023_20261221_profile_email_lock.sql และสิทธิ์ฐานข้อมูล');
        return $s;
    }
    private static function one($db, string $sql, array $params = []): ?array
    {
        $s = self::query($db, $sql, $params); $row = sqlsrv_fetch_array($s, SQLSRV_FETCH_ASSOC); sqlsrv_free_stmt($s); return $row ?: null;
    }
    private static function execute($db, string $sql, array $params = []): int
    {
        $s = self::query($db, $sql, $params); $changed = sqlsrv_rows_affected($s); sqlsrv_free_stmt($s); return $changed;
    }
    private static function canSet(): bool
    {
        return !ProfileContext::impersonating() || (int)($_SESSION['impersonation_admin']['user_type'] ?? 0) === 2;
    }
    private static function employee($db, string $userId, bool $lock = false): array
    {
        $hint = $lock ? ' WITH (UPDLOCK,HOLDLOCK)' : '';
        $row = self::one($db, 'SELECT e.dc_emp_id,e.c_email FROM NMU_DATACENTER.dbo.dc_user u JOIN NMU_DATACENTER.dbo.dc_emp e'.$hint.' ON e.dc_emp_id=u.dc_emp_id WHERE u.dc_user_id=? AND u.i_enable=1 AND u.i_delete=2 AND e.i_enable=1 AND e.i_delete=2', [$userId]);
        if (!$row) { http_response_code(404); throw new RuntimeException('บัญชีนี้ยังไม่มีข้อมูลพนักงานที่เชื่อมโยง'); }
        $row['c_email'] = trim((string)($row['c_email'] ?? ''));
        $version = self::one($db, 'SELECT email_version FROM dbo.DOCS_PROFILE_EMAIL_STATE WHERE employee_id=?', [$row['dc_emp_id']]);
        $row['version'] = (int)($version['email_version'] ?? 0);
        return $row;
    }
    private static function request($db, string $userId, array $employee): ?array
    {
        return self::one($db, "SELECT TOP 1 request_id,status FROM dbo.DOCS_EMAIL_RESET_REQUEST WHERE user_id=? AND employee_id=? AND original_email=? AND email_version=? ORDER BY request_id DESC", [$userId,$employee['dc_emp_id'],$employee['c_email'],$employee['version']]);
    }
    public static function profile($db): array
    {
        $employee = self::employee($db, ProfileContext::userId());
        $request = self::request($db, ProfileContext::userId(), $employee);
        $status = $request['status'] ?? null;
        $canSave = self::canSet() && ($employee['c_email'] === '' || $status === 'APPROVED');
        return ['email'=>$employee['c_email'], 'email_version'=>$employee['version'], 'can_save'=>$canSave,
            'locked'=>!$canSave, 'request_status'=>$status,
            'can_request'=>!ProfileContext::impersonating() && $employee['c_email'] !== '' && !in_array($status,['PENDING','APPROVED'],true),
            'setting_as_admin'=>ProfileContext::impersonating() && self::canSet()];
    }
    public static function save($db, string $email): void
    {
        $email = trim($email);
        if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$email)) throw new InvalidArgumentException('กรุณาระบุอีเมลที่ถูกต้อง');
        if (!self::canSet()) {http_response_code(403);throw new RuntimeException('ไม่มีสิทธิ์ตั้งอีเมลขณะสวมสิทธิ์');}
        if (!sqlsrv_begin_transaction($db)) throw new RuntimeException('เริ่มบันทึกอีเมลไม่สำเร็จ');
        try {
            $uid = ProfileContext::userId();
            $employee = self::employee($db,$uid,true);
            $request = self::request($db,$uid,$employee);
            if ($employee['c_email'] !== '' && ($request['status'] ?? '') !== 'APPROVED') {
                http_response_code(403); throw new RuntimeException('อีเมลบันทึกแล้ว กรุณาขอให้ admin ปลดล็อกก่อนแก้ไข');
            }
            if ($email === $employee['c_email']) throw new InvalidArgumentException('กรุณาระบุอีเมลใหม่ที่ต่างจากเดิม');
            $changed = self::execute($db, "UPDATE NMU_DATACENTER.dbo.dc_emp SET c_email=? WHERE dc_emp_id=? AND i_enable=1 AND i_delete=2 AND LTRIM(RTRIM(ISNULL(c_email,'')))=?", [$email,$employee['dc_emp_id'],$employee['c_email']]);
            if ($changed!==1) {http_response_code(409);throw new RuntimeException('ข้อมูลอีเมลเปลี่ยนแล้ว กรุณาเปิดโปรไฟล์ใหม่');}
            $changed = self::execute($db, 'UPDATE dbo.DOCS_PROFILE_EMAIL_STATE SET email_version=email_version+1,updated_at=SYSDATETIME() WHERE employee_id=?', [$employee['dc_emp_id']]);
            if (!$changed) self::execute($db, 'INSERT dbo.DOCS_PROFILE_EMAIL_STATE(employee_id,email_version) VALUES (?,1)', [$employee['dc_emp_id']]);
            if (($request['status'] ?? '') === 'APPROVED') self::execute($db, "UPDATE dbo.DOCS_EMAIL_RESET_REQUEST SET status='CONSUMED',consumed_at=SYSDATETIME() WHERE request_id=? AND status='APPROVED'", [$request['request_id']]);
            self::execute($db, "UPDATE dbo.DOCS_EMAIL_RESET_REQUEST SET status='STALE' WHERE employee_id=? AND status IN ('PENDING','APPROVED')", [$employee['dc_emp_id']]);
            if (!sqlsrv_commit($db)) throw new RuntimeException('ยืนยันการบันทึกอีเมลไม่สำเร็จ');
            error_log('Profile email saved: user='.$uid.' employee='.$employee['dc_emp_id'].' version='.($employee['version']+1));
        } catch (Throwable $e) {sqlsrv_rollback($db);throw $e;}
    }
    public static function requestReset($db): void
    {
        if (ProfileContext::impersonating()) {http_response_code(403);throw new RuntimeException('ไม่สามารถขอปลดล็อกอีเมลขณะสวมสิทธิ์');}
        if (!sqlsrv_begin_transaction($db)) throw new RuntimeException('ส่งคำขอไม่สำเร็จ');
        try {
            $uid = ProfileContext::userId(); $employee = self::employee($db,$uid,true);
            $request = self::request($db,$uid,$employee);
            if ($employee['c_email']==='' || ($request['status']??'')==='APPROVED') throw new RuntimeException('คุณสามารถบันทึกอีเมลได้อยู่แล้ว');
            if (($request['status']??'')!=='PENDING') {
                $row=self::one($db, 'INSERT dbo.DOCS_EMAIL_RESET_REQUEST(user_id,employee_id,original_email,email_version) OUTPUT INSERTED.request_id VALUES (?,?,?,?)', [$uid,$employee['dc_emp_id'],$employee['c_email'],$employee['version']]);
                $id=$row['request_id'];
                self::execute($db, "INSERT dbo.DOCS_NOTIFICATION(user_id,docs_id,notification_type,title,message,email_request_id) SELECT CONVERT(nvarchar(100),dc_user_id),NULL,'EMAIL_RESET_REQUEST',N'มีคำขอปลดล็อกอีเมล',?,? FROM NMU_DATACENTER.dbo.dc_user WHERE i_type_user=2 AND i_enable=1 AND i_delete=2", ['ผู้ใช้ ID '.$uid.' ขอเปลี่ยนอีเมล กรุณาตรวจสอบเจ้าของบัญชีก่อนปลดล็อก',$id]);
            }
            if (!sqlsrv_commit($db)) throw new RuntimeException('ส่งคำขอไม่สำเร็จ');
        } catch (Throwable $e) {sqlsrv_rollback($db);throw $e;}
    }
    public static function approveReset($db, int $id): void
    {
        AdminDocuments::requireAdmin();
        if (!sqlsrv_begin_transaction($db)) throw new RuntimeException('ปลดล็อกอีเมลไม่สำเร็จ');
        try {
            $request=self::one($db,'SELECT user_id,employee_id,original_email,email_version,status FROM dbo.DOCS_EMAIL_RESET_REQUEST WHERE request_id=?',[$id]);
            if (!$request) throw new RuntimeException('ไม่พบคำขอ');
            $employee=self::employee($db,(string)$request['user_id'],true);
            if ((int)$employee['dc_emp_id']!==(int)$request['employee_id'] || $employee['c_email']!==$request['original_email'] || $employee['version']!==(int)$request['email_version']) {
                http_response_code(409);throw new RuntimeException('ข้อมูลบัญชีหรืออีเมลเปลี่ยนแล้ว ให้ผู้ใช้ส่งคำขอใหม่');
            }
            $changed=self::execute($db,"UPDATE dbo.DOCS_EMAIL_RESET_REQUEST SET status='APPROVED',approved_by=?,approved_at=SYSDATETIME() WHERE request_id=? AND status='PENDING'",[ProfileContext::userId(),$id]);
            if ($changed!==1) {http_response_code(409);throw new RuntimeException('คำขอนี้ดำเนินการแล้ว');}
            self::execute($db,"UPDATE dbo.DOCS_NOTIFICATION SET read_at=COALESCE(read_at,SYSDATETIME()) WHERE email_request_id=? AND notification_type='EMAIL_RESET_REQUEST'",[$id]);
            self::execute($db,"INSERT dbo.DOCS_NOTIFICATION(user_id,docs_id,notification_type,title,message,email_request_id) VALUES (?,NULL,'EMAIL_RESET_APPROVED',N'ปลดล็อกอีเมลแล้ว',N'admin อนุญาตให้แก้อีเมลได้หนึ่งครั้ง เปิดโปรไฟล์เพื่อบันทึกอีเมลใหม่และยืนยัน OTP อีกครั้ง',?)",[(string)$request['user_id'],$id]);
            if (!sqlsrv_commit($db)) throw new RuntimeException('ปลดล็อกอีเมลไม่สำเร็จ');
            error_log('Email reset approved: admin='.ProfileContext::userId().' request='.$id.' user='.$request['user_id']);
        } catch (Throwable $e) {sqlsrv_rollback($db);throw $e;}
    }
}
