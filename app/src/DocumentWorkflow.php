<?php
declare(strict_types=1);

final class DocumentWorkflow
{
    public static function key(array $member): string
    {
        return json_encode([trim((string) ($member['user_id'] ?? '')), !empty($member['review_action']), !empty($member['sign_action']), !empty($member['approve_action'])]);
    }

    // PDF placements are independent of the route: one person/duty is one step.
    public static function uniqueRoute(array $route): array
    {
        $unique = [];
        foreach ($route as $member) {
            if (!is_array($member)) throw new InvalidArgumentException('ข้อมูลเส้นทาง Workflow ไม่ถูกต้อง');
            $key = self::key($member);
            if (!isset($unique[$key])) $unique[$key] = $member;
        }
        return array_values($unique);
    }

    // The caller holds the DOCS_HDR update lock for the entire operation.
    public static function current($db, int $docsId): array
    {
        $stmt = sqlsrv_query($db, "SELECT TOP (1) docs_dtl_id,user_id,wf_order,review_action,sign_action,approve_action FROM dbo.DOCS_DTL WITH (UPDLOCK,HOLDLOCK) WHERE docs_id=? AND sign_status='PENDING' ORDER BY wf_order,docs_dtl_id", [$docsId]);
        if (!$stmt) throw new RuntimeException('อ่านหน้าที่ WF ปัจจุบันไม่สำเร็จ');
        $unit = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($stmt);
        if (!$unit) throw new RuntimeException('รายการนี้ดำเนินการครบแล้ว กรุณาโหลดข้อมูลใหม่');
        return $unit;
    }

    public static function dutyParams(array $unit): array
    {
        return [(string) $unit['user_id'], (int) !empty($unit['review_action']), (int) !empty($unit['sign_action']), (int) !empty($unit['approve_action'])];
    }

    public static function fieldsForDuty(array $fields, array $unit): array
    {
        $selected = [];
        foreach ($fields as $field) {
            if (!is_array($field)) continue;
            $userId = trim((string) (($field['user_id'] ?? '') ?: ($field['assigneeId'] ?? '')));
            if ($userId !== (string) $unit['user_id']) continue;
            $actions = is_array($field['actions'] ?? null) ? $field['actions'] : [];
            $member = ['user_id'=>$userId];
            foreach (['review','sign','approve'] as $action) {
                $value = $field[$action . 'Action'] ?? $actions[$action] ?? true;
                $member[$action . '_action'] = in_array($value, [true, 1, '1', 'true'], true);
            }
            if (self::key($member) === self::key($unit)) $selected[] = $field;
        }
        if (!$selected) throw new RuntimeException('ไม่พบบล็อกสำหรับหน้าที่ WF ปัจจุบัน กรุณาโหลดข้อมูลเอกสารใหม่');
        return $selected;
    }
}
