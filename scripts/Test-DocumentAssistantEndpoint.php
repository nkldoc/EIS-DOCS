<?php
declare(strict_types=1);
// Isolated HTTP-handler tests with fake auth/SQL; no production bootstrap/config.
$root = dirname(__DIR__);
$folder = sys_get_temp_dir() . '/assistant-endpoint-' . bin2hex(random_bytes(8));
mkdir($folder);
$source = file_get_contents($root . '/app/public/docMain/document-assistant.php');
$fixture = <<<'PHP'
class Auth {
    static function check(): bool { return $GLOBALS['scenario'] !== 'unauthenticated'; }
    static function impersonating(): bool { return $GLOBALS['scenario'] === 'impersonating'; }
}
class Database {
    static function connect($name = '') {
        if (session_status() === PHP_SESSION_ACTIVE) throw new RuntimeException('Session lock still held during SQL');
        return $name;
    }
}
define('SQLSRV_FETCH_ASSOC', 2);
function safeCmp($a,$b) { return hash_equals($a,$b); }
function sqlsrv_query($db,$sql,$params) {
    if (str_contains($sql,'DOCS_HDR')) {
        if ($params !== [401,0,'7']) throw new RuntimeException('Document auth not bound to effective identity');
        return ['row'=>$GLOBALS['scenario']==='forbidden-document' ? false : ['docs_id'=>401,'doc_no'=>'PR-TEST','pdf_doc_id'=>'safe.pdf','file_path'=>'']];
    }
    if ($params !== ['7']) throw new RuntimeException('Email not resolved from effective identity');
    return ['row'=>['c_email'=>'profile@example.test']];
}
function sqlsrv_fetch_array($stmt,$mode) { return $stmt['row']; }
function sqlsrv_free_stmt($stmt) {}
function sqlsrv_close($db) {}
PHP;
$source = str_replace("require_once dirname(__DIR__, 2) . '/src/bootstrap.php';", $fixture, $source);
$source = str_replace("require_once dirname(__DIR__, 2) . '/src/AssistantEmail.php';", 'require_once ' . var_export($root.'/app/src/AssistantEmail.php', true) . ';', $source);
$source = str_replace('file_get_contents(\'php://input\', false, null, 0, 32769)', 'file_get_contents($GLOBALS["inputFile"])', $source);
file_put_contents($folder.'/endpoint.php', $source);
$setup = <<<'PHP'
<?php
declare(strict_types=1);
$scenario=$argv[1];
$inputFile=__DIR__.'/input.json';
ini_set('session.use_cookies','0'); session_save_path(__DIR__); session_id('assistant-'.$scenario); session_start();
$_SESSION=['auth'=>['user_id'=>7,'user_type'=>1,'login_instance'=>'fixture'],'app_csrf'=>'csrf-fixture'];
if($scenario==='chat-reset-pending'){
    $config=require getenv('EIS_DOCS_ASSISTANT_CONFIG');
    if(!is_dir($config['state_directory']))mkdir($config['state_directory'],0700,true);
    $scope='assistant|7|'.session_id().'|fixture|';
    file_put_contents($config['state_directory'].'/'.hash('sha256',$scope).'.json',json_encode(['work'=>['chat'=>['token'=>'stale-fixture','expires'=>time()+180]]]));
}
$_SERVER['REQUEST_METHOD']=$scenario==='method'?'DELETE':($scenario==='status'?'GET':'POST');
$_SERVER['HTTP_X_CSRF_TOKEN']=$scenario==='csrf'?'bad':'csrf-fixture';
ob_start(); include __DIR__.'/endpoint.php'; $body=ob_get_clean();
echo json_encode(['status'=>http_response_code()?:200,'body'=>json_decode($body,true)]);
PHP;
file_put_contents($folder.'/runner.php', $setup);
file_put_contents($folder.'/config.php', '<?php return ' . var_export(['state_directory'=>$folder.'/state','api_key'=>'','model'=>'','smtp_host'=>'','mail_from'=>''], true) . ';');
putenv('EIS_DOCS_ASSISTANT_CONFIG='.$folder.'/config.php');
$checks=0;
try {
    foreach (['unauthenticated'=>401,'csrf'=>403,'method'=>405,'invalid-action'=>400,'impersonating'=>403,'forbidden-document'=>403,'status'=>200,'history'=>200,'missing-ai'=>503,'chat-history'=>200,'chat-reset'=>200,'chat-reset-pending'=>200,'chat'=>503] as $scenario=>$expected) {
        $action=match($scenario) {'invalid-action'=>'invalid','impersonating'=>'otp-send','missing-ai'=>'question','chat-history'=>'chat-history','chat-reset'=>'chat-reset','chat-reset-pending'=>'chat-reset','chat'=>'chat',default=>'history'};
        file_put_contents($folder.'/input.json',json_encode(['action'=>$action,'docs_id'=>401,'user_id'=>999,'email'=>'attacker@example.test','question'=>'ตรวจเอกสาร']));
        $lines=[]; $code=0;
        exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($folder.'/runner.php').' '.escapeshellarg($scenario),$lines,$code);
        $result=json_decode(implode("\n",$lines),true);
        if($code!==0 || ($result['status']??0)!==$expected) throw new RuntimeException('Handler scenario failed: '.$scenario.' '.implode("\n",$lines));
        if($scenario==='status' && (($result['body']['email']??'')!=='profile@example.test' || ($result['body']['ai_ready']??true)!==false)) throw new RuntimeException('Incorrect profile/config status');
        if($scenario==='chat-reset-pending') {
            $scope='assistant|7|assistant-chat-reset-pending|fixture|';
            $state=json_decode(file_get_contents($folder.'/state/'.hash('sha256',$scope).'.json'),true);
            if(($result['body']['cancelled']??false)!==true || isset($state['work']['chat'])) throw new RuntimeException('Pending chat reset did not cancel its work marker');
        }
        $checks++;
    }
    echo "PASS: $checks handler checks: login, CSRF, method, action, impersonation, document access, profile recipient, history, chat reset and missing service configuration\n";
} finally {
    putenv('EIS_DOCS_ASSISTANT_CONFIG');
    foreach(glob($folder.'/state/*.json') as $file) unlink($file);
    if(is_dir($folder.'/state')) rmdir($folder.'/state');
    foreach(glob($folder.'/*') as $file) if(is_file($file)) unlink($file);
    rmdir($folder);
}
