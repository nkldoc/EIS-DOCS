<?php
declare(strict_types=1);
// Run: php -n scripts/test-pin-impersonation.php. No live database access.
if(function_exists('sqlsrv_connect'))throw new RuntimeException('Run with php -n');
require_once __DIR__.'/../app/src/UserPin.php';
if(($argv[1]??'')==='--case'){
    $case=$argv[2];$log=$argv[3];$events=[];$requestStatus=null;
    ini_set('error_log',$log.'.audit');
    $pins=['100'=>['pin_hash'=>password_hash('654321',PASSWORD_DEFAULT),'pin_version'=>5,'reset_allowed'=>0,'failed_attempts'=>0,'locked'=>0]];
    $new=in_array($case,['admin-create','own-create','profile-create','csrf','confirm','invalid','commit-failure','not-admin','missing-admin-id'],true);
    if(!$new)$pins['200']=['pin_hash'=>password_hash('654321',PASSWORD_DEFAULT),'pin_version'=>7,'reset_allowed'=>in_array($case,['admin-reset','own-reset'],true)?1:0,'failed_attempts'=>0,'locked'=>0];
    if(in_array($case,['admin-reset','own-reset'],true))$requestStatus='APPROVED';
    $before=$pins;
    $_SESSION=['app_csrf'=>'test','pin_sign_grants'=>[99=>['grant'=>'previous']],'auth'=>['user_id'=>'200','user_type'=>3]];
    if(!str_starts_with($case,'own-'))$_SESSION['impersonation_admin']=['user_id'=>'100','user_type'=>$case==='not-admin'?3:2];
    if($case==='missing-admin-id')unset($_SESSION['impersonation_admin']['user_id']);
    $_SERVER['REQUEST_METHOD']=str_starts_with($case,'profile-')?'GET':'POST';
    $_SERVER['HTTP_X_CSRF_TOKEN']=$case==='csrf'?'invalid':'test';
    $payload=['pin'=>$case==='invalid'?'123':'123456','confirm_pin'=>$case==='confirm'?'999999':($case==='invalid'?'123':'123456'),'user_id'=>'100'];
    if($case==='request-reset')$payload=['action'=>'request_reset'];
    register_shutdown_function(static function()use($log,$before,&$pins,&$events,&$requestStatus){file_put_contents($log,json_encode(['before'=>$before,'pins'=>$pins,'events'=>$events,'request_status'=>$requestStatus,'session'=>$_SESSION]));});
    define('SQLSRV_FETCH_ASSOC',2);
    class Auth{public static function check(){return true;}public static function impersonating(){return isset($_SESSION['impersonation_admin']);}}
    class DocumentAccess{public static function userId(){return '200';}}
    class Database{public static function connect($name){return true;}}
    function safeCmp($a,$b){return hash_equals($a,$b);}
    function sqlsrv_query($db,$sql,$params=[]){
        global $pins,$requestStatus;
        $rows=[];
        if(str_contains($sql,'SELECT p.reset_allowed')){if(isset($pins[$params[0]]))$rows=[['reset_allowed'=>$pins[$params[0]]['reset_allowed'],'request_status'=>$requestStatus]];}
        elseif(str_contains($sql,'SELECT pin_hash,pin_version')){if(isset($pins[$params[0]]))$rows=[$pins[$params[0]]];}
        elseif(str_contains($sql,'INSERT dbo.DOCS_USER_PIN'))$pins[$params[0]]=['pin_hash'=>$params[1],'pin_version'=>1,'reset_allowed'=>0,'failed_attempts'=>0,'locked'=>0];
        elseif(str_contains($sql,'UPDATE dbo.DOCS_USER_PIN SET pin_hash=?,reset_allowed=0')){$pins[$params[1]]['pin_hash']=$params[0];$pins[$params[1]]['reset_allowed']=0;$pins[$params[1]]['pin_version']++;}
        elseif(str_contains($sql,"SET status='CONSUMED'"))$requestStatus='CONSUMED';
        else throw new RuntimeException('Unexpected SQL in PIN test');
        return(object)['rows'=>$rows];
    }
    function sqlsrv_fetch_array($s,$mode){return array_shift($s->rows);}function sqlsrv_free_stmt($s){}function sqlsrv_close($db){}function sqlsrv_errors(){return [];}
    function sqlsrv_begin_transaction($db){global $events,$snapshot,$pins,$requestStatus;$events[]='begin';$snapshot=[$pins,$requestStatus];return true;}
    function sqlsrv_commit($db){global $events,$case;if($case==='commit-failure')return false;$events[]='commit';return true;}
    function sqlsrv_rollback($db){global $events,$snapshot,$pins,$requestStatus;$events[]='rollback';[$pins,$requestStatus]=$snapshot;return true;}
    $source=file_get_contents(__DIR__.'/../app/public/docMain/profile-pin.php');
    $source=preg_replace('/^require_once .*;$/m','',$source);
    $source=str_replace("file_get_contents('php://input')",var_export(json_encode($payload),true),$source);
    eval(substr($source,5));exit;
}
function check($value,$message){if(!$value)throw new RuntimeException($message);}
foreach(['admin-create','admin-reset','admin-locked','not-admin','missing-admin-id','own-create','own-reset','csrf','confirm','invalid','commit-failure','request-reset','profile-create','profile-locked']as $case){
    $log=tempnam(sys_get_temp_dir(),'pin_impersonation_');
    try{
        $lines=[];exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(__FILE__).' --case '.escapeshellarg($case).' '.escapeshellarg($log).' 2>NUL',$lines,$code);
        $result=json_decode(implode("\n",$lines),true,512,JSON_THROW_ON_ERROR);$state=json_decode(file_get_contents($log),true,512,JSON_THROW_ON_ERROR);
        $ok=in_array($case,['admin-create','admin-reset','own-create','own-reset','profile-create','profile-locked'],true);
        check($code===0&&$result['success']===$ok,'PIN response mismatch: '.$case);
        check($state['pins']['100']===$state['before']['100'],'Administrator PIN was modified');
        if(str_starts_with($case,'profile-')){
            check($result['can_edit']===($case==='profile-create'),'Wrong edit capability while impersonating');
            check($result['setting_as_admin']===true&&$result['can_request']===false,'Wrong impersonation profile');
            check($state['pins']===$state['before'],'GET modified PIN');continue;
        }
        if(!$ok){check($state['pins']===$state['before'],'Rejected PIN change modified data: '.$case);continue;}
        check(password_verify('123456',$state['pins']['200']['pin_hash']),'Target PIN not hashed correctly');
        check($state['pins']['200']['pin_hash']!=='123456','Plaintext PIN stored');
        check(!isset($state['session']['pin_sign_grants']),'PIN setup left old signing grants');
        check($result['can_edit']===false,'Successful PIN setup did not relock editing');
        if(str_ends_with($case,'reset'))check($state['request_status']==='CONSUMED'&&$state['pins']['200']['pin_version']===8,'Reset approval/version not consumed');
        if(str_starts_with($case,'admin-')){
            $audit=file_get_contents($log.'.audit');
            check(str_contains($audit,'admin=100 user=200'),'Missing actor/target audit');
            check(!str_contains($audit,'123456')&&!str_contains($audit,$state['pins']['200']['pin_hash']),'PIN or hash leaked to audit');
        }
    }finally{unlink($log);if(is_file($log.'.audit'))unlink($log.'.audit');}
}
echo "PASS: admin impersonated PIN create/unlocked reset, target identity, hashing/audit, locked/non-admin denial, CSRF/confirmation, rollback and grant invalidation\n";
