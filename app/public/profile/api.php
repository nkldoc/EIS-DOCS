<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
$db=null;
try{
    $account=profileBridgeAccount(true);
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if(!in_array($method,['GET','POST'],true))throw new AssistantException('Method ไม่ถูกต้อง',405);
    $kind=(string)($_GET['kind']??'');
    if(!in_array($kind,['email','pin','assistant'],true))throw new AssistantException('คำสั่งไม่ถูกต้อง',400);
    $csrf=$_SESSION['app_csrf'];$body=[];
    if($method==='POST'){
        if(!safeCmp($csrf,(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'')))throw new AssistantException('คำขอหมดอายุ กรุณาเปิดโปรไฟล์ใหม่',403);
        $raw=file_get_contents('php://input',false,null,0,8193);
        if(strlen($raw)>8192)throw new AssistantException('คำขอใหญ่เกินไป',413);
        $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($body))throw new AssistantException('รูปแบบคำขอไม่ถูกต้อง',400);
    }
    $scope='profile-bridge|'.$account['user_id'].'|'.session_id();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($kind==='email'||$kind==='pin'){
        $db=Database::connect('docs');
        if($method==='POST'){
            $action=(string)($body['action']??'save');
            if(!in_array($action,['save','request_reset'],true))throw new AssistantException('คำสั่งไม่ถูกต้อง',400);
            if($kind==='email'){
                if($action==='request_reset')ProfileEmail::requestReset($db);
                else ProfileEmail::save($db,(string)($body['email']??''));
            }else{
                if($action==='request_reset')UserPin::requestReset($db);
                else{
                    $pin=(string)($body['pin']??'');
                    if($pin!==(string)($body['confirm_pin']??''))throw new AssistantException('รหัส PIN ยืนยันไม่ตรงกัน');
                    UserPin::verify($db,'',$pin);
                }
            }
        }
        $result=['success'=>true,...($kind==='email'?ProfileEmail::profile($db):UserPin::profile($db))];
    }else{
        $action=$method==='GET'?'status':(string)($body['action']??'');
        if(!in_array($action,['status','otp-send','otp-verify'],true))throw new AssistantException('การเชื่อมต่อนี้ใช้ได้เฉพาะโปรไฟล์',403);
        $config=DocumentAssistant::config();$email='';$version=0;
        $db=Database::connect();
        try{$identity=DocumentAssistant::profileEmail($db,(string)$account['user_id'],true);$email=$identity['email'];$version=$identity['version'];}
        catch(AssistantException $e){if($action!=='status'||$e->status!==422)throw $e;}
        finally{sqlsrv_close($db);$db=null;}
        $result=AssistantState::transaction($config['state_directory'],$scope,static function(array &$state)use($action,$config,$email,$version,$body,$csrf):array{
            if($action==='status')return ['success'=>true,'csrf'=>$csrf,'email'=>$email,'verified'=>AssistantEmail::verified($state,$email,time(),$version),'mail_ready'=>AssistantEmail::ready($config),'ai_ready'=>!empty($config['api_key'])&&!empty($config['model']),'impersonating'=>false];
            if($action==='otp-send'){
                AssistantEmail::issue($state,$email,static fn($to,$subject,$text)=>AssistantEmail::send($config,$to,$subject,$text),time(),$version);
                return ['success'=>true,'message'=>'ส่งรหัสไปยังอีเมลในโปรไฟล์แล้ว ใช้ได้ 10 นาที'];
            }
            AssistantEmail::verify($state,$email,trim((string)($body['code']??'')),time(),$version);
            return ['success'=>true,'verified'=>true,'message'=>'ยืนยันอีเมลแล้ว'];
        });
    }
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    if($e instanceof AssistantException){http_response_code($e->status);$message=$e->getMessage();}
    elseif($e instanceof InvalidArgumentException || $e instanceof JsonException){http_response_code(422);$message='ข้อมูลไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง';}
    else{if(http_response_code()<400)http_response_code(500);$message=in_array(http_response_code(),[403,409],true)?$e->getMessage():'ระบบโปรไฟล์ยังไม่พร้อม กรุณาติดต่อผู้ดูแล';error_log('Profile bridge API: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());}
    echo json_encode(['success'=>false,'message'=>$message],JSON_UNESCAPED_UNICODE);
}finally{if($db!==null)sqlsrv_close($db);}
