<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST')profileBridgeAccept((string)($_POST['ticket']??''));
    elseif(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new AssistantException('Method ไม่ถูกต้อง',405);
    $account=profileBridgeAccount();$origin=profileBridgeOrigin();
    header("Content-Security-Policy: frame-ancestors 'self' $origin");
    $template=file_get_contents(dirname(__DIR__,2).'/templates/profile-card.html');
    if($template===false)throw new AssistantException('ไฟล์โปรไฟล์ยังอัปเดตไม่ครบ',503);
    $escape=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    preg_match('/^./u',$account['full_name'],$initial);
    $card=strtr($template,['{{USER_INITIAL}}'=>$escape($initial[0]??'U'),'{{USER_FULL_NAME}}'=>$escape($account['full_name']),'{{USER_NAME}}'=>$escape($account['username']),'{{USER_ROLE}}'=>$escape($account['cost_name']),'{{USER_COST_CODE}}'=>$escape($account['cost_code'])]);
    $csrf=$escape($_SESSION['app_csrf']);session_write_close();
}catch(Throwable $e){
    http_response_code($e instanceof AssistantException?$e->status:403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="th"><meta charset="utf-8"><p>เปิดโปรไฟล์ไม่สำเร็จ กรุณาปิดหน้าต่างแล้วเปิด “ตั้งค่าส่วนตัว” จาก Supplies อีกครั้ง หากยังไม่ได้ให้ผู้ดูแลตรวจการเชื่อมต่อ</p></html>';
    error_log('Profile bridge entry: '.get_class($e));exit;
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="app-csrf" content="<?=$csrf?>"><title>โปรไฟล์ผู้ใช้ · Supplies / EIS-DOCS</title>
<link rel="stylesheet" href="../docMain/style.css"><link rel="stylesheet" href="../docMain/pin-ui.css?v=20261221-profile-bridge">
<style>html,body{margin:0;background:transparent;min-height:100%;font-family:'Segoe UI',Tahoma,sans-serif}.profile-bridge-page{max-width:500px;margin:auto;padding:12px}.profile-bridge-page .user-panel-box{width:100%;max-height:none;overflow:visible;box-sizing:border-box}.profile-bridge-page .profile-hero{margin-top:16px}.profile-bridge-page .user-panel-content{display:block}.profile-bridge-page .modal-head{position:relative}.profile-bridge-page .modal-box{margin:0}body{background:#f2f6f5}</style></head><body><main class="profile-bridge-page"><div class="modal-box user-panel-box" role="dialog" aria-modal="true" aria-labelledby="bridgeProfileTitle">
<div class="modal-head"><span class="modal-icon">👤</span><div><h3 id="bridgeProfileTitle">โปรไฟล์ผู้ใช้</h3><p>ข้อมูลบัญชีเดียวกับ Supplies และ EIS-DOCS</p></div><button class="modal-close" type="button" id="bridgeProfileClose" aria-label="ปิดโปรไฟล์">✕</button></div>
<?=$card?>
<button type="button" data-user-action="profile" id="bridgeProfileLoad" hidden>โหลดโปรไฟล์</button></div></main>
<script>window.EISProfileEndpoints={email:'api.php?kind=email',pin:'api.php?kind=pin',assistant:'api.php?kind=assistant'};</script>
<script src="../docMain/profile-email.js?v=20261221-profile-bridge-dual-endpoint"></script><script src="../docMain/profile-pin.js?v=20261221-profile-bridge"></script><script src="../docMain/document-assistant.js?v=20261221-profile-bridge"></script>
<script>document.getElementById('bridgeProfileClose').onclick=function(){parent.postMessage({type:'EIS_PROFILE_CLOSE'},<?=json_encode($origin,JSON_HEX_TAG|JSON_HEX_AMP)?>);};document.getElementById('bridgeProfileLoad').click();</script></body></html>
