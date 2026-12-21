<?php
declare(strict_types=1);
// Endpoint security with fake services; no live SQL, mail or profile changes.
$root=dirname(__DIR__);$folder=sys_get_temp_dir().'/email-api-'.bin2hex(random_bytes(8));mkdir($folder);
$source=file_get_contents($root.'/app/public/docMain/profile-email.php');
$mocks= <<<'PHP'
class Auth {static function check(){return $GLOBALS['scenario']!=='login';}}
class Database {static function connect($name){if($name!=='docs')throw new RuntimeException('wrong database');return null;}}
class ProfileEmail {
 static function profile($db){return ['email'=>'saved@example.test','can_save'=>false,'can_request'=>true];}
 static function save($db,$email){if($email!=='requested@example.test')throw new RuntimeException('wrong payload');$GLOBALS['saved']=true;}
 static function requestReset($db){$GLOBALS['requested']=true;}
}
function safeCmp($a,$b){return hash_equals($a,$b);}
function sqlsrv_close($db){}
PHP;
$source=str_replace("require_once dirname(__DIR__,2).'/src/bootstrap.php';",$mocks,$source);
$source=str_replace("require_once dirname(__DIR__,2).'/src/ProfileEmail.php';",'',$source);
$source=str_replace("file_get_contents('php://input')",'file_get_contents(__DIR__.\'/input.json\')',$source);
file_put_contents($folder.'/endpoint.php',$source);
$runner= <<<'PHP'
<?php
$scenario=$argv[1];$_SESSION=['app_csrf'=>'fixture'];
$_SERVER['REQUEST_METHOD']=$scenario==='method'?'DELETE':($scenario==='read'?'GET':'POST');
$_SERVER['HTTP_X_CSRF_TOKEN']=$scenario==='csrf'?'wrong':'fixture';
ob_start();
register_shutdown_function(static function(){
 $body=ob_get_clean();
 echo json_encode(['status'=>http_response_code()?:200,'body'=>json_decode($body,true),'saved'=>!empty($GLOBALS['saved']),'requested'=>!empty($GLOBALS['requested'])]);
});
include __DIR__.'/endpoint.php';
PHP;
file_put_contents($folder.'/runner.php',$runner);$checks=0;
try {
 foreach(['login'=>401,'csrf'=>403,'method'=>405,'invalid'=>422,'malformed'=>422,'read'=>200,'save'=>200,'reset'=>200] as $scenario=>$expected){
  file_put_contents($folder.'/input.json',$scenario==='malformed'?'{':json_encode(['action'=>$scenario==='invalid'?'unknown':($scenario==='reset'?'request_reset':'save'),'email'=>'requested@example.test']));
  $lines=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($folder.'/runner.php').' '.escapeshellarg($scenario),$lines,$exit);
  $result=json_decode(implode("\n",$lines),true);
  if($exit!==0 || ($result['status']??0)!==$expected)throw new RuntimeException('Endpoint scenario failed: '.$scenario);
  if($expected!==200 && ($result['saved']||$result['requested']))throw new RuntimeException('Denied request reached mutation');
  if($scenario==='save'&&!$result['saved'])throw new RuntimeException('Save not dispatched');
  if($scenario==='reset'&&!$result['requested'])throw new RuntimeException('Reset not dispatched');
  $checks++;
 }
 echo "PASS: $checks profile email endpoint checks (login, CSRF, method, malformed input, action, read/save/reset routing)\n";
} finally {foreach(glob($folder.'/*') as $file)unlink($file);rmdir($folder);}
