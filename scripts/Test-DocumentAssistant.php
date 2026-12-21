<?php
declare(strict_types=1);
// Run php -n scripts/Test-DocumentAssistant.php. No SQL/API/SMTP connections.
require_once dirname(__DIR__) . '/app/src/AssistantEmail.php';
$checks = 0;
function assistantCheck(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
function assistantFails(callable $fn, int $status): void {
    try { $fn(); } catch (AssistantException $e) { assistantCheck($e->status === $status, 'Unexpected failure status'); return; }
    throw new RuntimeException('Expected failure');
}
$sanitized = DocumentAssistant::failureCode(0, 400, json_encode(['error'=>['status'=>'INVALID_ARGUMENT','message'=>'secret-value-do-not-display','details'=>[['reason'=>'API_KEY_INVALID'],['reason'=>'secret-value-do-not-display']]]]));
assistantCheck(str_contains($sanitized,'API_KEY_INVALID') && !str_contains($sanitized,'secret-value'), 'Diagnostics must exclude raw messages and non-status values');
assistantCheck(str_contains(DocumentAssistant::failureCode(60,0,'<html>private data</html>'),'status=UNKNOWN'), 'Handle non-JSON transport errors safely');
$state = [];
$retryNow=0.0; $retryCalls=0; $timeouts=[];
$retryResult=DocumentAssistant::requestWithRetry(static function (int $timeout) use (&$retryCalls,&$timeouts): array {
    $timeouts[]=$timeout; $retryCalls++;
    return ['raw'=>'{}','errno'=>0,'status'=>$retryCalls<5?503:200];
}, static function () use (&$retryNow): float {return $retryNow;}, static function (int $ms) use (&$retryNow): void {$retryNow+=$ms/1000;});
assistantCheck($retryCalls===5 && $retryResult['status']===200,'Transient 503 must recover within four retries');
assistantCheck($timeouts[4]<$timeouts[0],'Retries must share a total time budget');
foreach ([400,403,404,429] as $noRetry) {
    $calls=0;
    DocumentAssistant::requestWithRetry(static function () use (&$calls,$noRetry): array {$calls++;return ['raw'=>'{}','errno'=>0,'status'=>$noRetry];});
    assistantCheck($calls===1,'Do not retry client/quota failures');
}
$retryNow=0.0; $retryCalls=0;
DocumentAssistant::requestWithRetry(static function () use (&$retryNow,&$retryCalls): array {$retryNow+=89;$retryCalls++;return ['raw'=>'{}','errno'=>0,'status'=>503];},static function () use (&$retryNow): float {return $retryNow;},static function(){throw new RuntimeException('No budget for retry');});
assistantCheck($retryCalls===1,'Do not exceed total retry budget');
$now = 10000;
$pdf = '%PDF-1.7 test document';
$captured = [];
$generator = static function (array $payload) use (&$captured): string { $captured[] = $payload; return 'หน้า 1: ตรวจสอบวันที่ให้ตรงกับใบแนบ'; };
$result = DocumentAssistant::review([], $state, 401, $pdf, 'วันที่ตรงกันหรือไม่', false, $generator, $now);
assistantCheck($result['success'] && !$result['summary'], 'Question result');
assistantCheck($captured[0]['contents'][0]['parts'][0]['inline_data']['data'] === base64_encode($pdf), 'Actual PDF must be included');
DocumentAssistant::review([], $state, 401, $pdf, 'ต้องแก้ตรงไหน', false, $generator, $now+1);
assistantCheck(count($captured[1]['contents']) === 5, 'Follow-up must include previous question and answer');
DocumentAssistant::review([], $state, 401, $pdf.' changed', 'ตรวจใหม่', false, $generator, $now+2);
assistantCheck(count($captured[2]['contents']) === 3, 'Changed PDF must reset context');
assistantFails(static function () use (&$state, $pdf, $generator, $now) { DocumentAssistant::review([], $state, 401, $pdf, '', false, $generator, $now); }, 422);
$bad = [];
assistantFails(static function () use (&$bad, $pdf, $now) { DocumentAssistant::review([], $bad, 1, $pdf, 'test', false, static fn()=>'', $now); }, 502);
for ($id=1; $id<=6; $id++) DocumentAssistant::review([], $state, $id, $pdf, 'test', false, $generator, $now+3);
assistantCheck(count($state['documents']) === 5 && isset($state['documents'][6]) && !isset($state['documents'][1]), 'Bounded storage must preserve numeric document IDs');

$chatState = [];
$chatPayloads = [];
$chatGenerator = static function (array $payload) use (&$chatPayloads): string { $chatPayloads[]=$payload; return 'คำตอบทั่วไป'; };
DocumentAssistant::chat($chatState, 'ช่วยร่างอีเมล', $chatGenerator, $now);
DocumentAssistant::chat($chatState, 'ปรับให้สั้นลง', $chatGenerator, $now+1);
assistantCheck(count($chatPayloads[1]['contents'])===3, 'General chat must retain context');
assistantCheck(!isset($chatState['documents']), 'General chat must not mix PDF state');
DocumentAssistant::chat($chatState, 'คำถามใหม่', $chatGenerator, $now+3602);
assistantCheck(count($chatPayloads[2]['contents'])===1, 'Expired general chat must reset');
assistantFails(static function () use (&$chatState,$chatGenerator,$now) { DocumentAssistant::chat($chatState,'',$chatGenerator,$now); },422);

$email = 'owner@example.test';
$sent = [];
$sender = static function (string $to, string $subject, string $body) use (&$sent) { $sent[] = compact('to','subject','body'); };
$state = [];
AssistantEmail::issue($state, $email, $sender, $now);
assistantCheck(count($sent) === 1 && $sent[0]['to'] === $email, 'OTP must go to profile address');
preg_match('/[0-9]{6}/', $sent[0]['body'], $match); $code = $match[0];
assistantCheck(!str_contains(json_encode($state), $code), 'OTP must not be stored in plain text');
assistantFails(static function () use (&$state,$email,$sender,$now) { AssistantEmail::issue($state,$email,$sender,$now+1); },429);
assistantFails(static function () use (&$state,$code,$now) { AssistantEmail::verify($state,'changed@example.test',$code,$now+2); },422);
AssistantEmail::verify($state,$email,$code,$now+3);
assistantCheck(AssistantEmail::verified($state,$email,$now+4), 'Valid OTP');
assistantCheck(!AssistantEmail::verified($state,$email,$now+4,1), 'Email version change must invalidate an older grant even for the same address');
assistantCheck(!AssistantEmail::verified($state,'changed@example.test',$now+4), 'Changing profile email invalidates grant');
assistantCheck(!AssistantEmail::verified($state,$email,$now+1804), 'Verification must expire');
assistantFails(static function () use (&$state,$email,$code,$now) { AssistantEmail::verify($state,$email,$code,$now+5); },422);
DocumentAssistant::review([], $state, 401, $pdf, '', true, $generator, $now+6);
AssistantEmail::summary($state,$email,401,hash('sha256',$pdf),'PR-TEST',$sender,$now+7);
assistantCheck(count($sent) === 2 && str_contains($sent[1]['body'], 'หน้า 1'), 'Send actual server-side summary');
assistantFails(static function () use (&$state,$email,$pdf,$sender,$now) { AssistantEmail::summary($state,$email,401,hash('sha256',$pdf),'PR-TEST',$sender,$now+8); },429);
assistantFails(static function () use (&$state,$email,$sender,$now) { AssistantEmail::summary($state,$email,401,'changed','PR-TEST',$sender,$now+70); },409);
assistantFails(static function () use (&$state,$pdf,$sender,$now) { AssistantEmail::summary($state,'changed@example.test',401,hash('sha256',$pdf),'PR-TEST',$sender,$now+70); },403);

$attempts = [];
AssistantEmail::issue($attempts,$email,$sender,$now);
for ($i=0;$i<5;$i++) assistantFails(static function () use (&$attempts,$email,$now) { AssistantEmail::verify($attempts,$email,'not-a-code',$now+1); },422);
assistantCheck($attempts['otp']['attempts'] === 5, 'OTP attempt limit');
preg_match('/[0-9]{6}/', end($sent)['body'], $match);
assistantFails(static function () use (&$attempts,$email,$match,$now) { AssistantEmail::verify($attempts,$email,$match[0],$now+2); },422);
$expired = [];
AssistantEmail::issue($expired,$email,$sender,$now,3);
preg_match('/[0-9]{6}/',end($sent)['body'],$versionCode);
assistantFails(static function () use (&$expired,$email,$versionCode,$now) {AssistantEmail::verify($expired,$email,$versionCode[0],$now+1,4);},422);
$expired = [];
AssistantEmail::issue($expired,$email,$sender,$now);
assistantFails(static function () use (&$expired,$email,$now) { AssistantEmail::verify($expired,$email,'123456',$now+601); },422);
$failedSend = [];
assistantFails(static function () use (&$failedSend,$email,$now) { AssistantEmail::issue($failedSend,$email,static function(){throw new AssistantException('SMTP failed',502);},$now); },502);
assistantCheck(empty($failedSend['otp']['hash']), 'Failed delivery must not leave usable OTP');

$directory = sys_get_temp_dir() . '/assistant-test-' . bin2hex(random_bytes(8));
try {
    assistantCheck(AssistantState::pending(['work'=>['chat'=>['expires'=>time()+1]]],'chat'),'Live work must remain pending');
    assistantCheck(!AssistantState::pending(['work'=>['chat'=>['expires'=>time()-1]]],'chat'),'Expired work must no longer block a conversation');
    $workResult=AssistantState::work($directory,'work-test','chat',static function (array &$snapshot) use ($directory): string {
        // A status/OTP request must remain possible while the AI operation runs.
        AssistantState::transaction($directory,'work-test',static function (array &$live): void {
            assistantCheck(AssistantState::pending($live,'chat'),'Pending work must be visible without waiting');
            $live['email_verified']=['email'=>'verified@example.test','expires'=>time()+60];
        });
        assistantFails(static fn()=>AssistantState::work($directory,'work-test','chat',static fn()=>null),409);
        $snapshot['chat']=['history'=>[['role'=>'model','parts'=>[['text'=>'done']]]],'expires'=>time()+3600];
        return 'done';
    });
    $workSaved=AssistantState::transaction($directory,'work-test',static fn(array &$s)=>$s);
    assistantCheck($workResult==='done' && isset($workSaved['chat']), 'AI result must be committed');
    assistantCheck(isset($workSaved['email_verified']) && !AssistantState::pending($workSaved,'chat'), 'Completion must preserve concurrent OTP updates and release pending state');
    assistantCheck($workSaved['limits']['review']['count']===1,'Work must reserve rate limit once');
    assistantFails(static fn()=>AssistantState::work($directory,'work-fail','chat',static function(){throw new AssistantException('provider failed',502);}),502);
    $failureSaved=AssistantState::transaction($directory,'work-fail',static fn(array &$s)=>$s);
    assistantCheck(!AssistantState::pending($failureSaved,'chat'),'Failed provider must clear pending work');
    assistantFails(static function () use ($directory) { AssistantState::transaction($directory,'test',static function (array &$s) { $s['attempts']=5; throw new AssistantException('wrong code'); }); },422);
    $saved = AssistantState::transaction($directory,'test',static fn(array &$s)=>$s);
    assistantCheck($saved['attempts'] === 5, 'Failed-attempt counter must persist');
    AssistantState::transaction($directory,'test',static function (array &$s) use ($directory) {
        assistantFails(static fn()=>AssistantState::transaction($directory,'test',static fn()=>null),409);
    });
    $other = AssistantState::transaction($directory,'other-user',static fn(array &$s)=>$s);
    assistantCheck($other === [], 'User state isolation');
} finally { foreach (glob($directory.'/*.json') as $file) unlink($file); if (is_dir($directory)) rmdir($directory); }
echo "PASS: $checks document assistant/OTP checks; no external services called\n";
