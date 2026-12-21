<?php
declare(strict_types=1);
require_once __DIR__ . '/DocumentAssistant.php';

final class AssistantEmail
{
    public static function ready(array $config): bool
    {
        return !empty($config['smtp_host']) && !empty($config['mail_from']);
    }

    public static function send(array $config, string $to, string $subject, string $body): void
    {
        $from = (string)($config['mail_from'] ?? '');
        if (!self::ready($config)) throw new AssistantException('ผู้ดูแลยังไม่ได้ตั้งค่าระบบ SMTP สำหรับส่งอีเมล', 503);
        foreach ([$from, $to] as $email) if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $email)) throw new AssistantException('ที่อยู่อีเมลไม่ถูกต้อง');
        $host = (string)$config['smtp_host'];
        $port = (int)($config['smtp_port'] ?? 587);
        $security = $config['smtp_security'] ?? 'starttls';
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || $port < 1 || $port > 65535 || !in_array($security, ['starttls','tls'], true)) throw new AssistantException('การตั้งค่า SMTP ไม่ถูกต้อง ต้องใช้ TLS', 503);
        if (!function_exists('curl_init') || !in_array('smtp', curl_version()['protocols'], true)) throw new AssistantException('PHP cURL ของ server ยังไม่รองรับ SMTP', 503);
        // Fold UTF-8 subjects without splitting a character between encoded words.
        $words = []; $word = '';
        foreach (preg_split('//u', $subject, -1, PREG_SPLIT_NO_EMPTY) as $character) {
            if (strlen($word . $character) > 39) { $words[] = '=?UTF-8?B?' . base64_encode($word) . '?='; $word = ''; }
            $word .= $character;
        }
        if ($word !== '') $words[] = '=?UTF-8?B?' . base64_encode($word) . '?=';
        $message = 'From: ' . $from . "\r\nTo: " . $to . "\r\nSubject: " . implode("\r\n ", $words) . "\r\n";
        $message .= 'Date: ' . gmdate('D, d M Y H:i:s') . " +0000\r\nMessage-ID: <" . bin2hex(random_bytes(16)) . '@' . substr(strrchr($from, '@'), 1) . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $message .= chunk_split(base64_encode($body), 76, "\r\n");
        $offset = 0;
        $curl = curl_init(($security === 'tls' ? 'smtps://' : 'smtp://') . $host . ':' . $port);
        curl_setopt_array($curl, [CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>25, CURLOPT_USE_SSL=>CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_MAIL_FROM=>$from, CURLOPT_MAIL_RCPT=>[$to],
            CURLOPT_UPLOAD=>true, CURLOPT_INFILESIZE=>strlen($message), CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_READFUNCTION=>static function ($curl, $stream, int $length) use ($message, &$offset): string {
                $chunk = substr($message, $offset, $length); $offset += strlen($chunk); return $chunk;
            }]);
        if (!empty($config['smtp_user'])) {
            curl_setopt($curl, CURLOPT_USERNAME, (string)$config['smtp_user']);
            curl_setopt($curl, CURLOPT_PASSWORD, (string)($config['smtp_password'] ?? ''));
        }
        $ok = curl_exec($curl); $errno = curl_errno($curl); $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
        if ($ok === false || $code < 200 || $code >= 300) {
            // Numeric diagnostics only: never log the SMTP transcript or credentials.
            error_log("Assistant SMTP failed: curl=$errno smtp=$code");
            throw new AssistantException("ส่งอีเมลไม่สำเร็จ (curl=$errno, SMTP=$code) กรุณาแจ้งผู้ดูแลก่อนส่งซ้ำ", 502);
        }
    }

    public static function verified(array $state, string $email, int $now, int $version = 0): bool
    {
        return ($state['email_verified']['email'] ?? '') === $email && ($state['email_verified']['expires'] ?? 0) > $now && (int)($state['email_verified']['version'] ?? 0) === $version;
    }

    public static function issue(array &$state, string $email, callable $send, int $now, int $version = 0): void
    {
        if (($state['otp']['sent'] ?? 0) > $now - 60) throw new AssistantException('กรุณารอ 60 วินาทีก่อนขอรหัสใหม่', 429);
        AssistantState::limit($state, 'otp_send', 3600, 5, $now);
        unset($state['email_verified']);
        $code = (string)random_int(100000, 999999);
        $state['otp'] = ['email'=>$email, 'version'=>$version, 'hash'=>password_hash($code, PASSWORD_DEFAULT), 'sent'=>$now, 'expires'=>$now+600, 'attempts'=>0];
        try { $send($email, 'รหัสยืนยันอีเมล EIS-DOCS', "รหัสยืนยันอีเมลของคุณคือ $code\nใช้ได้ภายใน 10 นาที ห้ามเปิดเผยรหัสนี้แก่ผู้อื่น\nหากคุณไม่ได้ร้องขอ สามารถละเว้นอีเมลนี้ได้"); }
        catch (Throwable $e) { unset($state['otp']['hash']); throw $e; }
    }

    public static function verify(array &$state, string $email, string $code, int $now, int $version = 0): void
    {
        $otp = $state['otp'] ?? [];
        if (($otp['email'] ?? '') !== $email || (int)($otp['version'] ?? 0) !== $version || ($otp['expires'] ?? 0) <= $now || empty($otp['hash']) || ($otp['attempts'] ?? 0) >= 5) throw new AssistantException('รหัสหมดอายุหรือถูกใช้แล้ว กรุณาขอรหัสใหม่');
        $state['otp']['attempts']++;
        if (!preg_match('/^[0-9]{6}$/D', $code) || !password_verify($code, $otp['hash'])) throw new AssistantException('รหัสยืนยันไม่ถูกต้อง');
        $state['email_verified'] = ['email'=>$email, 'version'=>$version, 'expires'=>$now+1800];
        unset($state['otp']);
    }

    public static function summary(array &$state, string $email, int $id, string $pdfHash, string $docNo, callable $send, int $now, int $version = 0): void
    {
        if (!self::verified($state, $email, $now, $version)) throw new AssistantException('กรุณายืนยันอีเมลจากโปรไฟล์ด้วย OTP ก่อนส่ง', 403);
        $document = $state['documents'][(string)$id] ?? [];
        $last = $document['last'] ?? [];
        if (empty($last['summary']) || ($document['expires'] ?? 0) <= $now || ($document['hash'] ?? '') !== $pdfHash) throw new AssistantException('กรุณาสรุปจุดแก้ไขจากเอกสารฉบับปัจจุบันก่อนส่งอีเมล', 409);
        $fingerprint = hash('sha256', $email . '|' . $id . '|' . $last['answer']);
        if (($state['last_mail']['fingerprint'] ?? '') === $fingerprint && ($state['last_mail']['at'] ?? 0) > $now-60) throw new AssistantException('สรุปฉบับนี้ส่งแล้ว กรุณารอ 60 วินาทีก่อนส่งซ้ำ', 429);
        AssistantState::limit($state, 'summary_mail', 3600, 5, $now);
        $send($email, 'EIS-DOCS: สรุปจุดแก้ไขเอกสาร ' . $docNo, "เอกสาร: $docNo\n\n" . $last['answer'] . "\n\nผลนี้จัดทำโดย AI เพื่อช่วยตรวจทาน ผู้รับผิดชอบต้องตรวจสอบก่อนแก้ไขหรืออนุมัติเอกสาร");
        $state['last_mail'] = ['fingerprint'=>$fingerprint, 'at'=>$now];
    }
}
