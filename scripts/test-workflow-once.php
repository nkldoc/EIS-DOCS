<?php
declare(strict_types=1);
// Isolated endpoint test with in-memory SQLSRV doubles. No real database writes.
// Run: php -n scripts/test-workflow-once.php
if (function_exists('sqlsrv_connect')) throw new RuntimeException('Run with php -n');
require_once __DIR__.'/../app/src/DocumentWorkflow.php';
if (($argv[1] ?? '') === '--case') {
    $case=$argv[2]; $log=$argv[3]; $rows=[]; $events=[]; $header='PENDING';
    for($i=1;$i<=30;$i++) {
        $person=intdiv($i-1,6);
        $rows[]=['docs_dtl_id'=>$i,'wf_order'=>$i,'user_id'=>(string)($person+1),'review_action'=>1,'sign_action'=>in_array($person,[2,4],true)?1:0,'approve_action'=>$person===4?1:0,'sign_status'=>'PENDING','decision'=>null,'rejection_reason'=>null,'review_marks_json'=>null,'signed_at'=>null];
    }
    $actor='1';$decision='PASS';
    if($case==='partial') foreach($rows as &$row){if($row['wf_order']<=3){$row['sign_status']='DONE';$row['signed_at']='old';}} unset($row);
    if(in_array($case,['sign','reject'],true)) {
        $actor=$case==='sign'?'3':'2';$decision=$case==='sign'?'SIGNED':'REJECT';
        foreach($rows as &$row)if((int)$row['user_id']<(int)$actor){$row['sign_status']='DONE';$row['signed_at']='old';} unset($row);
    }
    if($case==='same-user-different-duty') { $rows=array_slice($rows,0,2);$rows[]=[...$rows[0],'docs_dtl_id'=>3,'wf_order'=>3,'sign_action'=>1]; }
    if($case==='resend') foreach($rows as &$row){if($row['user_id']==='2'){$row['decision']='REJECT';$row['rejection_reason']='Fix';$row['signed_at']='old';}} unset($row);
    if($case==='complete') foreach($rows as &$row){if($row['user_id']!=='1')$row['sign_status']='DONE';} unset($row);
    if($case==='wrong-user') $actor='2';
    $before=$rows;
    $current=array_values(array_filter($rows,fn($r)=>$r['sign_status']==='PENDING'))[0];
    $_SESSION=['app_csrf'=>'test','pin_sign_grants'=>[99=>['user_id'=>$actor,'expires'=>time()+300,'pin_version'=>7,'workflow_key'=>DocumentWorkflow::key($current),'workflow_row_id'=>$case==='stale-grant'?999:$current['docs_dtl_id'],'decision'=>$case==='wrong-decision'?'SIGNED':$decision]]];
    if($case==='expired-pin') $_SESSION['pin_sign_grants'][99]['expires']=0;
    $_SERVER['REQUEST_METHOD']='POST';$_SERVER['HTTP_X_CSRF_TOKEN']=$case==='csrf'?'invalid':'test';
    $payload=['action'=>'mark_signed','docs_id'=>99,'user_id'=>$actor,'decision'=>$decision,'rejection_reason'=>$decision==='REJECT'?'Fix':''];
    register_shutdown_function(static function()use($log,&$rows,&$events,&$header,$before){file_put_contents($log,json_encode(['rows'=>$rows,'events'=>$events,'header'=>$header,'before'=>$before,'session'=>$_SESSION]));});
    define('SQLSRV_FETCH_ASSOC',2);
    class Auth { public static function check(){return true;} public static function user(){global $actor;return ['user_id'=>$actor];} }
    class Database { public static function connect($name){return true;} }
    class DocumentAccess { public static function isAdministrator(){return false;} }
    function safeCmp($a,$b){return hash_equals($a,$b);}
    if(!function_exists('mb_strlen')){function mb_strlen($s,$encoding){return strlen($s);}}
    function sqlsrv_query($db,$sql,$params=[]){
        global $case,$rows,$events,$header;
        $affected=0;$result=[];
        if(str_contains($sql,'SELECT pin_version')) $result=$case==='revoked-pin'?[]:[['pin_version'=>7]];
        elseif(str_contains($sql,'SELECT docs_id FROM dbo.DOCS_HDR')) $result=[['docs_id'=>99]];
        elseif(str_contains($sql,'SELECT TOP (1) docs_dtl_id')) $result=array_slice(array_values(array_filter($rows,fn($r)=>$r['sign_status']==='PENDING')),0,1);
        elseif(str_contains($sql,"SET sign_status = 'DONE'")) {
            if($case==='update-failure')return false;
            if($case!=='zero-affected')foreach($rows as &$row) {
                if($row['sign_status']!=='PENDING'||$row['user_id']!==$params[4]||$row['review_action']!=$params[5]||$row['sign_action']!=$params[6]||$row['approve_action']!=$params[7])continue;
                $row['sign_status']='DONE';$row['decision']=$params[0];$row['rejection_reason']=$params[1];$row['review_marks_json']=$params[2];$row['signed_at']='now';$affected++;
            } unset($row);
        }
        elseif(str_contains($sql,'SELECT TOP (1) user_id,review_action')) $result=[$rows[0]];
        elseif(str_contains($sql,"SET sign_status = 'PENDING'")) {
            foreach($rows as &$row)if(($row['user_id']===$params[1]&&$row['review_action']==$params[2]&&$row['sign_action']==$params[3]&&$row['approve_action']==$params[4])||$row['decision']==='REJECT') {
                $row['sign_status']='PENDING';if($row['decision']!=='REJECT'){$row['decision']=$row['rejection_reason']=$row['review_marks_json']=$row['signed_at']=null;}$affected++;
            } unset($row);
        }
        elseif(str_contains($sql,'SELECT COUNT(*) AS pending_count')) $result=[['pending_count'=>count(array_filter($rows,fn($r)=>$r['sign_status']==='PENDING'))]];
        elseif(str_contains($sql,'UPDATE dbo.DOCS_HDR SET status')) $header=$params[0];
        elseif(str_contains($sql,'SELECT doc_no')) $result=[['doc_no'=>'test']];
        elseif(str_contains($sql,'SELECT TOP (1) user_id, wf_order')) $result=array_slice(array_values(array_filter($rows,fn($r)=>$r['sign_status']==='PENDING')),0,1);
        else throw new RuntimeException('Unexpected SQL in test: '.$sql);
        return (object)['rows'=>$result,'affected'=>$affected];
    }
    function sqlsrv_fetch_array($s,$mode){return array_shift($s->rows);}
    function sqlsrv_free_stmt($s){} function sqlsrv_close($db){} function sqlsrv_errors(){return [];}
    function sqlsrv_rows_affected($s){return $s->affected;}
    function sqlsrv_begin_transaction($db){global $events,$snapshot,$rows,$header;$events[]='begin';$snapshot=[$rows,$header];return true;}
    function sqlsrv_commit($db){global $events;$events[]='commit';return true;}
    function sqlsrv_rollback($db){global $events,$snapshot,$rows,$header;$events[]='rollback';[$rows,$header]=$snapshot;return true;}
    function createWorkflowNotification($db,$user,$id,$order,$type,$title,$message){global $events;$events[]=['notification'=>$user,'type'=>$type];return ['user_id'=>$user];}
    function publishWorkflowNotification($notice){global $events;$events[]=['published'=>$notice['user_id']];}
    $source=file_get_contents(__DIR__.'/../app/public/docMain/documents.php');
    $source=preg_replace('/^require_once .*;$/m','',$source);
    $source=str_replace("file_get_contents('php://input')",var_export(json_encode($payload),true),$source);
    eval(substr($source,5));exit;
}
function check($value,$message){if(!$value)throw new RuntimeException($message);}
$route=[];for($i=0;$i<30;$i++)$route[]=['user_id'=>(string)intdiv($i,6),'review_action'=>true,'sign_action'=>false];
check(count(DocumentWorkflow::uniqueRoute($route))===5,'Saved route must have five units');
$route[]=['user_id'=>'0','review_action'=>true,'sign_action'=>true];
check(count(DocumentWorkflow::uniqueRoute($route))===6,'Different duty collapsed');
$fields=[];for($i=1;$i<=6;$i++)$fields[]=['user_id'=>'1','page'=>$i,'reviewAction'=>true,'signAction'=>false,'approveAction'=>false];
$fields[]=['user_id'=>'1','reviewAction'=>true,'signAction'=>true,'approveAction'=>false];
check(count(DocumentWorkflow::fieldsForDuty($fields,['user_id'=>'1','review_action'=>1,'sign_action'=>0,'approve_action'=>0]))===6,'PDF fields were not scoped by duty across pages');
foreach(['partial','sign','same-user-different-duty','reject','resend','complete','wrong-user','wrong-decision','stale-grant','csrf','expired-pin','revoked-pin','update-failure','zero-affected'] as $case){
    $log=tempnam(sys_get_temp_dir(),'wf_once_');
    try{
        $lines=[];exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(__FILE__).' --case '.escapeshellarg($case).' '.escapeshellarg($log).' 2>NUL',$lines,$code);
        $response=json_decode(implode("\n",$lines),true,512,JSON_THROW_ON_ERROR);$state=json_decode(file_get_contents($log),true,512,JSON_THROW_ON_ERROR);
        $ok=in_array($case,['partial','sign','same-user-different-duty','reject','resend','complete'],true);
        check($code===0&&$response['success']===$ok,'Response mismatch: '.$case);
        if(!$ok){check($state['rows']===$state['before'],'Failure changed route: '.$case);if(in_array($case,['update-failure','zero-affected'],true))check(isset($state['session']['pin_sign_grants'][99]),'Rollback lost the receipt needed for safe retry');continue;}
        check(in_array('commit',$state['events'],true),'Missing commit');
        check(!isset($state['session']['pin_sign_grants'][99]),'Successful completion did not consume the grant');
        $notices=array_values(array_filter($state['events'],fn($e)=>is_array($e)&&isset($e['notification'])));
        if($case==='partial'){check(count(array_filter($state['rows'],fn($r)=>$r['user_id']==='1'&&$r['sign_status']==='DONE'))===6,'Partial WF was not completed in one action');check($state['rows'][0]['signed_at']==='old','Old audit time changed');check($notices[0]['notification']==='2','Did not advance to next person');}
        if($case==='sign')check($notices[0]['notification']==='4','Signer did not advance to next WF');
        if($case==='same-user-different-duty')check($state['rows'][2]['sign_status']==='PENDING','Future duty incorrectly completed');
        if($case==='reject'){check($state['header']==='REJECTED','Reject header lost');check(count(array_filter($state['rows'],fn($r)=>$r['user_id']==='1'&&$r['sign_status']==='PENDING'))===6,'WF1 duplicates not reset together');check($notices[0]['notification']==='1','Not returned to WF1');check($state['rows'][6]['rejection_reason']==='Fix','Reject history lost');}
        if($case==='resend')check($notices[0]['notification']==='2'&&$state['rows'][6]['rejection_reason']==='Fix','Resend skipped reviewer or erased feedback');
        if($case==='complete')check($state['header']==='COMPLETED'&&!$notices,'Final WF not completed');
    }finally{unlink($log);}
}
echo "PASS: one action per person/duty, partial legacy rows, all-page fields, next WF, reject/resend, PIN/CSRF/ownership/stale-grant guards and rollback\n";
