<?php
declare(strict_types=1);
$profileRuntime=require dirname(__DIR__,2).'/config/runtime.php';
if(session_status()===PHP_SESSION_NONE){
    $directory=getenv('EIS_DOCS_SESSION_DIR')?:'';
    $sessionConfig=dirname(__DIR__,2).'/config/session.'.$profileRuntime['environment'].'.php';
    if($directory===''&&is_file($sessionConfig))$directory=(string)((require $sessionConfig)['directory']??'');
    if($directory!=='')session_save_path($directory);
    session_name('EIS_DOCS_PROFILE_BRIDGE');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/eis-docs/profile/','secure'=>$profileRuntime['environment']==='production'||(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'httponly'=>true,'samesite'=>'Lax']);
    if(!session_start()){http_response_code(503);exit('ระบบโปรไฟล์ยังไม่พร้อม');}
}
require_once dirname(__DIR__,2).'/src/bootstrap.php';
require_once dirname(__DIR__,2).'/src/ProfileContext.php';
require_once dirname(__DIR__,2).'/src/ProfileBridgeTicket.php';
require_once dirname(__DIR__,2).'/src/ProfileEmail.php';
require_once dirname(__DIR__,2).'/src/AssistantEmail.php';
header('Cache-Control: no-store, private');

function profileBridgeEnvironment(): string {global $profileRuntime;return $profileRuntime['environment']==='production'?'production':'local';}
function profileBridgeOrigin(): string
{
    return (string)($_SESSION['profile_bridge']['origin']??(profileBridgeEnvironment()==='production'?'https://eis.nmu.ac.th':'https://dev-eis.nmu.ac.th'));
}
function profileBridgeAccept(string $ticket): void
{
    $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
    $allowed=profileBridgeEnvironment()==='production'?['https://eis.nmu.ac.th']:['https://dev-eis.nmu.ac.th','http://dev-eis.nmu.ac.th','http://localhost','http://127.0.0.1'];
    if(!in_array($origin,$allowed,true))throw new AssistantException('ต้นทางเปิดโปรไฟล์ไม่ได้รับอนุญาต',403);
    $keyFile=Presence::directory().'/supplies.secret';
    if(!is_readable($keyFile))throw new AssistantException('ยังไม่ได้ตั้งค่าการเชื่อมโปรไฟล์ Supplies',503);
    $claims=ProfileBridgeTicket::verify($ticket,trim(file_get_contents($keyFile)),profileBridgeEnvironment());
    $config=DocumentAssistant::config();
    ProfileBridgeTicket::consume($claims,static fn(callable $callback)=>AssistantState::transaction($config['state_directory'],'profile-ticket:'.$claims['uid'],$callback));
    if(!session_regenerate_id(true))throw new AssistantException('เริ่มโปรไฟล์ไม่สำเร็จ',503);
    $_SESSION=['profile_bridge'=>['uid'=>$claims['uid'],'source_session'=>$claims['source_session'],'expires'=>time()+900,'origin'=>$origin],'app_csrf'=>bin2hex(random_bytes(32))];
}
function profileBridgeAccount(bool $releaseSession=false): array
{
    $bridge=$_SESSION['profile_bridge']??[];
    if(($bridge['expires']??0)<=time() || empty($bridge['uid']))throw new AssistantException('โปรไฟล์หมดเวลา กรุณาปิดแล้วเปิดตั้งค่าส่วนตัวจาก Supplies ใหม่',401);
    $directory=Presence::directory();
    if(!is_dir($directory)||!is_readable($directory))throw new AssistantException('ตรวจ session ของ Supplies ไม่สำเร็จ',503);
    if(is_file($directory.'/revoked/'.$bridge['source_session']))throw new AssistantException('Supplies ออกจากระบบแล้ว กรุณาเข้าสู่ระบบใหม่',401);
    if($releaseSession && session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $db=Database::connect();
    try{
        $s=sqlsrv_query($db,'SELECT dc_user_id,dc_emp_id,dc_cost_id,c_user_name,c_full_name,i_type_user FROM dbo.dc_user WHERE dc_user_id=? AND i_enable=1 AND i_delete=2',[(int)$bridge['uid']]);
        if(!$s)throw new AssistantException('ตรวจบัญชีโปรไฟล์ไม่สำเร็จ',503);
        $row=sqlsrv_fetch_array($s,SQLSRV_FETCH_ASSOC);sqlsrv_free_stmt($s);
        if(!$row)throw new AssistantException('บัญชีนี้ถูกปิดใช้งานหรือไม่พบในระบบกลาง',403);
    }finally{sqlsrv_close($db);}
    $account=['user_id'=>(int)$row['dc_user_id'],'employee_id'=>(int)$row['dc_emp_id'],'username'=>(string)$row['c_user_name'],'full_name'=>(string)$row['c_full_name'],'user_type'=>(int)$row['i_type_user'],'cost_name'=>'ผู้ใช้งานระบบ','cost_code'=>''];
    ProfileContext::useBridge($account);
    return $account;
}
