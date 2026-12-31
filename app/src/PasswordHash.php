<?php
/**
 * เก็บและตรวจรหัสผ่านของ dc_user (ไฟล์นี้ต้องเหมือนกันทุกระบบ: NMU_permission, NMU, NMU_EIS, FM-NMU, EIS-ERP, EIS-DOCS)
 *
 * แบบเดิม : md5(รหัส)            แบบใหม่ : bcrypt(md5(รหัส))
 * ครอบ md5 ไว้ข้างในเพื่อแปลงบัญชีเดิมได้ทันทีโดยผู้ใช้ใช้รหัสเดิม และรหัสยาวเกิน 72 ไบต์ไม่ถูก bcrypt ตัด
 *
 * อ่านได้ทั้งสองแบบเสมอ แต่จะเขียนแบบใหม่ต่อเมื่อ NMU_DATACENTER.dbo.dc_password_setting.i_enable = 1
 * ห้ามเปิดจนกว่าทุกระบบจะมีไฟล์นี้ ระบบที่ยังเทียบ md5 เองจะ login ไม่ได้
 */
final class PasswordHash
{
    private const COST = 12;
    private const NO_MATCH = '!'; // ไม่ตรงกับ hash แบบใดเลย

    public static function isLegacy(?string $stored): bool
    {
        return preg_match('/^[a-f0-9]{32}$/iD', trim((string)$stored)) === 1;
    }

    public static function verify(?string $plain, ?string $stored): bool
    {
        $stored = trim((string)$stored);
        $md5 = md5((string)$plain);
        return self::isLegacy($stored) ? hash_equals(strtolower($stored), $md5) : password_verify($md5, $stored);
    }

    /** ค่าที่จะบันทึกลง c_password เมื่อตั้งหรือเปลี่ยนรหัส */
    public static function make($db, ?string $plain): string
    {
        $md5 = md5((string)$plain);
        return self::enabled($db) ? self::wrap($md5) : $md5;
    }

    public static function wrap(string $md5): string
    {
        return password_hash(strtolower($md5), PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    public static function needsUpgrade($db, ?string $stored): bool
    {
        return self::isLegacy($stored) && self::enabled($db);
    }

    /**
     * คืนค่า c_password ที่เก็บอยู่ของบัญชีที่รหัสตรง เพื่อใช้แทน md5(...) ใน "c_password = ?" ของ SQL เดิม
     * ถ้าเปิดแบบใหม่แล้วจะแปลงแถวนั้นให้ด้วย แปลงไม่สำเร็จก็ยัง login ด้วยค่าเดิมได้
     * $table และ $key ต้องเป็นค่าคงที่ในโค้ด ห้ามรับจากผู้ใช้
     */
    public static function lookup($db, string $table, string $key, $value, ?string $plain, bool $upgrade = true): string
    {
        $conn = self::connection($db);
        $stmt = @sqlsrv_query($conn, "SELECT c_password FROM {$table} WHERE {$key} = ? AND i_enable = 1 AND i_delete = 2", [$value]);
        if (!$stmt) return self::NO_MATCH;
        $stored = [];
        while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) $stored[] = (string)$row['c_password'];
        sqlsrv_free_stmt($stmt);

        foreach (array_unique($stored) as $hash) {
            if (!self::verify($plain, $hash)) continue;
            if (!$upgrade || !self::needsUpgrade($db, $hash)) return $hash;
            // ชื่อผู้ใช้ซ้ำที่รหัสเดียวกันต้องได้ hash เดียวกัน เพื่อให้ SQL login ยังพบทุกแถวเหมือนเดิม
            $new = self::wrap($hash);
            $stmt = @sqlsrv_query($conn, "UPDATE {$table} SET c_password = ? WHERE c_password = ? AND c_user_name IN (SELECT c_user_name FROM {$table} WHERE {$key} = ?)", [$new, $hash, $value]);
            if ($stmt && sqlsrv_rows_affected($stmt) > 0) return $new;
            if (!$stmt) error_log('PasswordHash upgrade failed: ' . json_encode(sqlsrv_errors()));
            return self::lookup($db, $table, $key, $value, $plain, false); // อีกคำขอแปลงไปก่อน หรือเขียนไม่ได้
        }
        return self::NO_MATCH;
    }

    public static function enabled($db): bool
    {
        $stmt = @sqlsrv_query(self::connection($db), "IF OBJECT_ID(N'NMU_DATACENTER.dbo.dc_password_setting') IS NULL SELECT 0 AS i_enable
            ELSE SELECT i_enable FROM NMU_DATACENTER.dbo.dc_password_setting", []);
        $row = $stmt ? sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC) : null;
        return (int)($row['i_enable'] ?? 0) === 1;
    }

    /** รับได้ทั้ง DatabaseServer และ connection ของ sqlsrv */
    private static function connection($db)
    {
        return is_object($db) && isset($db->conn) ? $db->conn : $db;
    }
}
