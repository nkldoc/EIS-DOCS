<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/src/bootstrap.php';
require_once dirname(__DIR__,2).'/src/ProfileEmail.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
if (!Auth::check()) {http_response_code(401);echo json_encode(['success'=>false,'message'=>'กรุณาเข้าสู่ระบบ'],JSON_UNESCAPED_UNICODE);exit;}
$db=null;
try {
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);throw new RuntimeException('Method ไม่ถูกต้อง');}
    if ($method==='POST') {
        if (empty($_SESSION['app_csrf']) || !safeCmp($_SESSION['app_csrf'],(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''))) {http_response_code(403);throw new RuntimeException('CSRF token ไม่ถูกต้อง');}
        $body=json_decode((string)file_get_contents('php://input'),true,16,JSON_THROW_ON_ERROR);
        $action=(string)($body['action']??'save');
        if (!in_array($action,['save','request_reset'],true)) throw new InvalidArgumentException('คำสั่งไม่ถูกต้อง');
    }
    $db=Database::connect('docs');
    if ($method==='POST') {
        if ($action==='request_reset') ProfileEmail::requestReset($db);
        else ProfileEmail::save($db,(string)($body['email']??''));
    }
    echo json_encode(['success'=>true,...ProfileEmail::profile($db)],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (http_response_code()<400) http_response_code($e instanceof InvalidArgumentException || $e instanceof JsonException?422:500);
    echo json_encode(['success'=>false,'message'=>$e instanceof JsonException?'รูปแบบข้อมูลไม่ถูกต้อง':$e->getMessage()],JSON_UNESCAPED_UNICODE);
} finally {if ($db!==null) sqlsrv_close($db);}