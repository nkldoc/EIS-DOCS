<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/AssistantEmail.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
$db = null;
try {
    if (!Auth::check()) throw new AssistantException('กรุณาเข้าสู่ระบบใหม่', 401);
    $user = $_SESSION['auth'];
    $userId = (string)$user['user_id'];
    $admin = (int)($user['user_type'] ?? 0) === 2;
    $impersonating = Auth::impersonating();
    $_SESSION['app_csrf'] ??= bin2hex(random_bytes(32));
    $csrf = $_SESSION['app_csrf'];
    // Bind OTP, results and conversations to this effective user and login session.
    $scope = 'assistant|' . $userId . '|' . session_id() . '|' . (string)($user['login_instance'] ?? '') . '|' . (string)($user['username'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET','POST'], true)) throw new AssistantException('Method ไม่ถูกต้อง', 405);
    $body = [];
    if ($method === 'POST') {
        if (!safeCmp($csrf, (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) throw new AssistantException('คำขอหมดอายุ กรุณาโหลดหน้าใหม่', 403);
        $raw = file_get_contents('php://input', false, null, 0, 32769);
        if (strlen($raw) > 32768) throw new AssistantException('คำขอใหญ่เกินไป', 413);
        $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($body)) throw new AssistantException('รูปแบบคำขอไม่ถูกต้อง', 400);
    }
    $action = $method === 'GET' ? 'status' : (string)($body['action'] ?? 'question');
    if (!in_array($action, ['status','question','summary','history','otp-send','otp-verify','send-summary','chat','chat-history','chat-reset'], true)) throw new AssistantException('คำสั่งไม่ถูกต้อง', 400);
    if ($impersonating && in_array($action, ['otp-send','otp-verify','send-summary'], true)) throw new AssistantException('กรุณากลับบัญชีจริงก่อนยืนยันหรือส่งอีเมล ไม่รองรับขณะสวมสิทธิ์', 403);
    // Never hold the PHP session lock during SQL, PDF retrieval, AI or SMTP calls.
    session_write_close();
    set_time_limit(150);
    $config = DocumentAssistant::config();
    $email = '';
    $emailVersion = 0;
    if (in_array($action, ['status','otp-send','otp-verify','send-summary'], true)) {
        $db = Database::connect();
        try { $emailIdentity = DocumentAssistant::profileEmail($db, $userId, true); $email=$emailIdentity['email']; $emailVersion=$emailIdentity['version']; }
        catch (AssistantException $e) { if ($action !== 'status' || $e->status !== 422) throw $e; }
        finally { sqlsrv_close($db); $db = null; }
    }
    $document = null;
    if (in_array($action, ['question','summary','history','send-summary'], true)) {
        $id = filter_var($body['docs_id'] ?? null, FILTER_VALIDATE_INT);
        $db = Database::connect('docs');
        try { $document = DocumentAssistant::document($db, (int)$id, $userId, $admin); }
        finally { sqlsrv_close($db); $db = null; }
    }
    $operation = static function (array &$state) use ($config, $action, $body, $document, $email, $emailVersion, $csrf, $impersonating): array {
        $now = time();
        $send = static fn(string $to, string $subject, string $text) => AssistantEmail::send($config, $to, $subject, $text);
        if ($action === 'status') return ['success'=>true, 'csrf'=>$csrf, 'email'=>$email, 'verified'=>AssistantEmail::verified($state, $email, $now, $emailVersion), 'ai_ready'=>!empty($config['api_key']) && !empty($config['model']), 'mail_ready'=>AssistantEmail::ready($config), 'impersonating'=>$impersonating];
        if ($action === 'otp-send') { AssistantEmail::issue($state, $email, $send, $now, $emailVersion); return ['success'=>true, 'message'=>'ส่งรหัสไปยังอีเมลในโปรไฟล์แล้ว ใช้ได้ 10 นาที']; }
        if ($action === 'otp-verify') { AssistantEmail::verify($state, $email, trim((string)($body['code'] ?? '')), $now, $emailVersion); return ['success'=>true, 'verified'=>true, 'message'=>'ยืนยันอีเมลแล้ว ใช้ส่งสรุปได้ภายใน 30 นาที']; }
        if ($action === 'chat-history') return ['success'=>true, 'history'=>($state['chat']['expires'] ?? 0)>$now ? ($state['chat']['history'] ?? []) : [], 'ai_ready'=>!empty($config['api_key']) && !empty($config['model']), 'pending'=>AssistantState::pending($state, 'chat')];
        if ($action === 'chat-reset') {
            $cancelled = AssistantState::pending($state, 'chat');
            unset($state['chat']);
            // Invalidate the token so an already-running request cannot save after reset.
            if (isset($state['work']) && is_array($state['work'])) unset($state['work']['chat']);
            return ['success'=>true, 'cancelled'=>$cancelled, 'message'=>$cancelled
                ? 'ยกเลิกการรอคำตอบแล้ว ผลเดิมจะไม่ถูกบันทึก แต่คำขอที่ส่งไปแล้วอาจยังประมวลผลต่อ'
                : 'เริ่มบทสนทนาใหม่แล้ว'];
        }
        if ($action === 'chat') {
            if (!function_exists('curl_init')) throw new AssistantException('PHP server ยังไม่เปิด cURL', 503);
            if (empty($config['api_key']) || empty($config['model'])) throw new AssistantException('ผู้ดูแลยังไม่ได้ตั้งค่า Gemini API key และ model', 503);
            return DocumentAssistant::chat($state, (string)($body['question'] ?? ''), static fn(array $payload) => DocumentAssistant::generate($config, $payload), $now, false);
        }
        $id = (int)$document['docs_id'];
        if ($action === 'history') {
            $conversation = $state['documents'][(string)$id] ?? [];
            if (($conversation['expires'] ?? 0) < $now) return ['success'=>true, 'history'=>[]];
            return ['success'=>true, 'history'=>$conversation['history'] ?? []];
        }
        if (!function_exists('curl_init')) throw new AssistantException('PHP server ยังไม่เปิด cURL', 503);
        if ($action !== 'send-summary' && (empty($config['api_key']) || empty($config['model']))) throw new AssistantException('ผู้ดูแลยังไม่ได้ตั้งค่า Gemini API key และ model', 503);
        $pdf = DocumentAssistant::pdf($config, $document);
        if ($action === 'send-summary') {
            if (AssistantState::pending($state, 'document:'.$id)) throw new AssistantException('กำลังตรวจเอกสาร กรุณารอผลก่อนส่งสรุป', 409);
            AssistantEmail::summary($state, $email, $id, hash('sha256', $pdf), (string)$document['doc_no'], $send, $now, $emailVersion);
            return ['success'=>true, 'message'=>'ส่งสรุปไปยังอีเมลที่ยืนยันในโปรไฟล์แล้ว'];
        }
        return DocumentAssistant::review($config, $state, $id, $pdf, (string)($body['question'] ?? ''), $action === 'summary', static fn(array $payload) => DocumentAssistant::generate($config, $payload), $now, false);
    };
    $result = in_array($action, ['chat','question','summary'], true)
        ? AssistantState::work($config['state_directory'], $scope, $action === 'chat' ? 'chat' : 'document:'.$document['docs_id'], $operation)
        : AssistantState::transaction($config['state_directory'], $scope, $operation);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if ($e instanceof AssistantException) { http_response_code($e->status); $message = $e->getMessage(); }
    elseif ($e instanceof JsonException) { http_response_code(400); $message = 'รูปแบบข้อมูลไม่ถูกต้อง'; }
    else { http_response_code(500); error_log('Document assistant failed: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine()); $message = 'บริการผู้ช่วยยังไม่พร้อม กรุณาติดต่อผู้ดูแล'; }
    echo json_encode(['success'=>false, 'message'=>$message], JSON_UNESCAPED_UNICODE);
} finally { if ($db !== null) sqlsrv_close($db); }
