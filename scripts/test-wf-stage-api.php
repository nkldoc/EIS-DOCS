<?php
declare(strict_types=1);
// Isolated SQLSRV doubles only. Run: php -n scripts/test-wf-stage-api.php
if (function_exists('sqlsrv_connect')) throw new RuntimeException('Run with php -n');
if (($argv[1] ?? '') === '--case') {
    $scenario = $argv[2];
    $logFile = $argv[3];
    $calls = [];
    register_shutdown_function(static function () use (&$calls, $logFile): void { file_put_contents($logFile, json_encode($calls)); });
    define('SQLSRV_FETCH_ASSOC', 2);
    class Auth {
        public static function check() { return true; }
        public static function user() { global $scenario; return ['user_id'=>$scenario === 'denied' ? 'other' : 'owner','user_type'=>$scenario === 'denied' ? 3 : 2,'cost_id'=>1,'employee_id'=>42]; }
    }
    class Database { public static function connect($name) { return true; } }
    function safeCmp($a,$b) { return hash_equals($a,$b); }
    if (!function_exists('mb_strlen')) { function mb_strlen($s,$encoding) { return strlen($s); } }
    function sqlsrv_query($db,$sql,$params=[]) {
        global $scenario,$calls;
        $calls[] = ['sql'=>$sql,'params'=>$params];
        if ($scenario === 'insert-failure' && str_contains($sql,'INSERT INTO dbo.WF_USER_HDR')) return false;
        if (str_contains($sql,'COL_LENGTH')) $rows = [['column_size'=>$scenario === 'missing-column' ? null : 4]];
        elseif (str_contains($sql,'SELECT stage_count')) $rows = [['stage_count'=>5]];
        elseif (str_contains($sql,'SELECT h.visibility')) $rows = [['visibility'=>'private','owner_user_id'=>'owner','owner_cost_id'=>1]];
        elseif (str_contains($sql,'SELECT COUNT(*) member_count')) $rows = [['member_count'=>0]];
        elseif (str_contains($sql,'SELECT wf_order FROM')) $rows = $scenario === 'duplicate-slot' ? [['wf_order'=>5],['wf_order'=>5]] : [['wf_order'=>5]];
        elseif (str_contains($sql,'SELECT user_id,wf_order')) $rows = match ($scenario) {
            'self-occupied' => [['user_id'=>'someone-else','wf_order'=>1]],
            'self-other-stage' => [['user_id'=>'owner','wf_order'=>3]],
            'self-already' => [['user_id'=>'owner','wf_order'=>1]],
            default => [],
        };
        elseif (str_contains($sql,'h.c_name AS group_id')) $rows = [['group_name'=>'test','user_id'=>null]];
        elseif (str_contains($sql,'SELECT TOP (100)')) $rows = [['id'=>'test','name'=>'test','visibility'=>'private','member_count'=>0,'stage_count'=>5]];
        else $rows = [];
        return (object)['rows'=>$rows];
    }
    function sqlsrv_fetch_array($stmt,$mode) { return array_shift($stmt->rows); }
    function sqlsrv_free_stmt($stmt) {}
    function sqlsrv_close($db) {}
    function sqlsrv_errors() { return []; }
    function sqlsrv_begin_transaction($db) { global $calls; $calls[]=['transaction'=>'begin']; return true; }
    function sqlsrv_commit($db) { global $calls; $calls[]=['transaction'=>'commit']; return true; }
    function sqlsrv_rollback($db) { global $calls; $calls[]=['transaction'=>'rollback']; return true; }
    function sqlsrv_rows_affected($stmt) { return 1; }
    $_SESSION = ['app_csrf'=>'test'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $scenario === 'csrf' ? 'invalid' : 'test';
    $payload = ['action'=>'create_group','group_name'=>'test','visibility'=>'private','stage_count'=>5];
    if ($scenario === 'eight') $payload['stage_count']=8;
    if ($scenario === 'invalid-count') $payload['stage_count']=0;
    if ($scenario === 'fraction-count') $payload['stage_count']=5.5;
    if (str_starts_with($scenario,'self-')) $payload=['action'=>'set_current_user_wf1','group_name'=>'test'];
    if (in_array($scenario,['fill-slot-five','duplicate-slot','denied'],true)) $payload=['action'=>'add_member','group_name'=>'test','user_id'=>'u5','dc_emp_id'=>'5','wf_order'=>5,'sign_action'=>true];
    if (in_array($scenario,['read-empty','read-list'],true)) {
        $_SERVER['REQUEST_METHOD']='GET';
        $_GET=$scenario === 'read-empty' ? ['group_id'=>'test'] : ['q'=>'test'];
    }
    $source = file_get_contents(__DIR__.'/../app/public/docMain/wf-groups.php');
    $source = str_replace("require_once dirname(__DIR__, 2) . '/src/bootstrap.php';",'', $source);
    $source = str_replace("file_get_contents('php://input')",var_export(json_encode($payload),true),$source);
    eval(substr($source,5));
    exit;
}
function check($value,$message) { if (!$value) throw new RuntimeException($message); }
foreach (['five','eight','invalid-count','fraction-count','missing-column','insert-failure','csrf','fill-slot-five','duplicate-slot','read-empty','read-list','denied','self-empty','self-occupied','self-other-stage','self-already'] as $case) {
    $log = tempnam(sys_get_temp_dir(),'wf_stage_test_');
    try {
        $lines=[];
        exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(__FILE__).' --case '.escapeshellarg($case).' '.escapeshellarg($log).' 2>NUL', $lines, $exitCode);
        $result=json_decode(implode("\n",$lines),true,512,JSON_THROW_ON_ERROR);
        $calls=json_decode(file_get_contents($log),true,512,JSON_THROW_ON_ERROR);
        $expected=in_array($case,['five','eight','fill-slot-five','read-empty','read-list','self-empty','self-already'],true);
        check($exitCode===0 && $result['success']===$expected,"Unexpected response: $case");
        $sql=array_column($calls,'sql');
        $transactions=array_column($calls,'transaction');
        if (in_array($case,['five','eight'],true)) {
            check(!array_filter($sql,fn($s)=>str_contains($s,'INSERT INTO dbo.WF_USER_DTL')),'Reserved stages inserted fake members');
            $updates=array_values(array_filter($calls,fn($c)=>isset($c['sql']) && str_contains($c['sql'],'SET stage_count=?')));
            check($updates[0]['params'][0]===($case==='eight'?8:5),'Stage count not persisted');
            check(in_array('commit',$transactions,true),'Creation not committed');
        }
        if ($case==='fill-slot-five') {
            $inserts=array_values(array_filter($calls,fn($c)=>isset($c['sql']) && str_contains($c['sql'],'INSERT INTO dbo.WF_USER_DTL')));
            check($inserts[0]['params'][3]===5,'WF5 was compacted to WF1');
            check(!array_filter($sql,fn($s)=>str_contains($s,'SET wf_order=')),'Unassigned slots were compacted');
        }
        if ($case==='read-empty') check($result['group']['stage_count']===5 && $result['group']['members']===[], 'Reload lost reserved empty stages');
        if ($case==='read-list') check($result['groups'][0]['stage_count']===5 && $result['groups'][0]['member_count']===0, 'Group selector lost empty group/count');
        if ($case==='denied') check(!in_array('begin',$transactions,true),'Unauthorized edit started a transaction');
        if (str_starts_with($case,'self-')) {
            check(!array_filter($sql,fn($s)=>str_contains($s,'UPDATE dbo.WF_USER_DTL')),'Selecting self moved other WF stages');
            $inserts=array_values(array_filter($calls,fn($c)=>isset($c['sql']) && str_contains($c['sql'],'INSERT INTO dbo.WF_USER_DTL')));
            check(count($inserts)===($case==='self-empty'?1:0),'Selecting self inserted duplicate/replaced member');
            if ($case==='self-empty') check($inserts[0]['params']===['owner','test',42],'Did not use authenticated user/employee');
            check(in_array($expected?'commit':'rollback',$transactions,true),'Self selection transaction incomplete');
        }
        if (in_array($case,['insert-failure','duplicate-slot'],true)) check(in_array('rollback',$transactions,true) && !in_array('commit',$transactions,true),'Failure not rolled back');
    } finally { unlink($log); }
}
echo "PASS: create 5/8 empty stages, count validation, migration guard, CSRF, rollback, preserve WF5 and reject occupied slot\n";
