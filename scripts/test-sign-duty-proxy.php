<?php
declare(strict_types=1);
// Run with php -n. SQL, PIN verification and curl are isolated doubles.
if(function_exists('sqlsrv_connect')||function_exists('curl_init'))throw new RuntimeException('Run with php -n');
require_once __DIR__.'/../app/src/DocumentWorkflow.php';
if(($argv[1]??'')==='--case'){
    $case=$argv[2];$log=$argv[3];$calls=0;$forwarded=[];$events=[];
    $unit=['docs_dtl_id'=>1,'wf_order'=>1,'user_id'=>'1','review_action'=>1,'sign_action'=>0,'approve_action'=>0];
    if($case==='future-user')$unit['user_id']='2';
    $response=json_encode(['success'=>true,'appliedFields'=>6]);
    $_SESSION=['app_csrf'=>'test'];
    if(in_array($case,['cached','cached-conflict'],true))$_SESSION['pin_sign_grants'][99]=['user_id'=>'1','expires'=>time()+300,'pin_version'=>7,'workflow_key'=>DocumentWorkflow::key($unit),'workflow_row_id'=>1,'decision'=>$case==='cached-conflict'?'REJECT':'PASS','http_status'=>200,'response'=>$response];
    $fields=[];for($i=1;$i<=6;$i++)$fields[]=['id'=>'field-'.$i,'user_id'=>'1','page'=>$i,'reviewAction'=>true,'signAction'=>false,'approveAction'=>false];
    $fields[]=['id'=>'future-duty','user_id'=>'1','page'=>20,'reviewAction'=>true,'signAction'=>true,'approveAction'=>false];
    $fields[]=['id'=>'other-user','user_id'=>'2','reviewAction'=>true,'signAction'=>false,'approveAction'=>false];
    if($case==='no-matching-fields')$fields=array_slice($fields,6);
    $_SERVER['REQUEST_METHOD']='POST';$_FILES=[];
    $_POST=['docs_id'=>99,'csrf'=>$case==='csrf'?'bad':'test','pin'=>'123456','docId'=>'test.pdf','user_id'=>$case==='wrong-user'?'2':'1','wf_order'=>$case==='stale-order'?7:1,'signatureFields'=>json_encode($fields),'reviewDecision'=>'PASS'];
    register_shutdown_function(static function()use($log,&$calls,&$forwarded,&$events){file_put_contents($log,json_encode(['calls'=>$calls,'fields'=>$forwarded,'events'=>$events,'session'=>$_SESSION]));});
    define('SQLSRV_FETCH_ASSOC',2);
    foreach(['CURLOPT_POST','CURLOPT_POSTFIELDS','CURLOPT_RETURNTRANSFER','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLINFO_HTTP_CODE']as $index=>$name)define($name,$index+1);
    class Auth{public static function check(){return true;}}
    class Database{public static function connect($name){return true;}}
    class DocumentAccess{public static function userId(){return '1';}}
    class UserPin{public static function verify($db,$pin){global $case;if($case==='bad-pin')throw new RuntimeException('Invalid PIN');return 7;}}
    function safeCmp($a,$b){return hash_equals($a,$b);}
    function sqlsrv_query($db,$sql,$params=[]){
        global $unit;
        if(str_contains($sql,'SELECT pin_version'))$rows=[['pin_version'=>7]];
        elseif(str_contains($sql,'SELECT h.docs_id'))$rows=[['docs_id'=>99]];
        elseif(str_contains($sql,'SELECT TOP (1) docs_dtl_id'))$rows=[$unit];
        else throw new RuntimeException('Unexpected SQL');
        return(object)['rows'=>$rows];
    }
    function sqlsrv_fetch_array($s,$mode){return array_shift($s->rows);}function sqlsrv_free_stmt($s){}function sqlsrv_close($db){}
    function sqlsrv_begin_transaction($db){global $events;$events[]='begin';return true;}
    function sqlsrv_commit($db){global $events;$events[]='commit';return true;}
    function sqlsrv_rollback($db){global $events;$events[]='rollback';return true;}
    function curl_init($url){return true;}
    function curl_setopt_array($curl,$options){global $forwarded;$forwarded=$options[CURLOPT_POSTFIELDS];}
    function curl_exec($curl){global $calls,$response;$calls++;return $response;}
    function curl_getinfo($curl,$option){global $case;return $case==='upstream-failure'?500:200;}
    function curl_close($curl){}
    $source=file_get_contents(__DIR__.'/../app/public/docMain/sign-with-pin.php');
    $source=preg_replace('/^require_once .*;$/m','',$source);
    eval(substr($source,5));exit;
}
function check($value,$message){if(!$value)throw new RuntimeException($message);}
foreach(['fresh','cached','cached-conflict','stale-order','csrf','wrong-user','bad-pin','no-matching-fields','future-user','upstream-failure']as $case){
    $log=tempnam(sys_get_temp_dir(),'sign_proxy_');
    try{
        $lines=[];exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(__FILE__).' --case '.escapeshellarg($case).' '.escapeshellarg($log).' 2>NUL',$lines,$code);
        $result=json_decode(implode("\n",$lines),true,512,JSON_THROW_ON_ERROR);$state=json_decode(file_get_contents($log),true,512,JSON_THROW_ON_ERROR);
        check($code===0,'Invalid endpoint output');
        if(in_array($case,['fresh','cached','upstream-failure'],true)){
            check($state['calls']===($case==='cached'?0:1),'Duplicate backend sign call: '.$case);
            if($case!=='cached'){
                $forwarded=json_decode($state['fields']['signatureFields'],true,512,JSON_THROW_ON_ERROR);
                check(count($forwarded)===6,'Wrong number of all-page fields');
                foreach($forwarded as $field)check($field['user_id']==='1'&&!$field['signAction'],'Future duty or other user was signed');
            }
            if($case==='upstream-failure')check(!isset($state['session']['pin_sign_grants'][99]),'Backend failure issued a completion grant');
            else check($result['success']&&$state['session']['pin_sign_grants'][99]['workflow_row_id']===1,'Completion grant not tied to current duty');
        }else check($state['calls']===0&&!isset($result['success']),'Rejected request reached backend: '.$case);
    }finally{unlink($log);}
}
echo "PASS: one backend call across all duty pages, retry cache, future-duty filtering, PIN/CSRF/identity/order checks and scoped completion grant\n";
