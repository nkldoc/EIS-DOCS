<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
Auth::requireLogin();
$_SESSION['app_csrf'] ??= bin2hex(random_bytes(32));
$csrf = htmlspecialchars($_SESSION['app_csrf'], ENT_QUOTES, 'UTF-8');
session_write_close();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
?>
<!doctype html>
<html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="app-csrf" content="<?=$csrf?>"><title>แชท AI · EIS-DOCS</title>
<link rel="stylesheet" href="ai-chat.css?v=20261221"></head>
<body><main class="ai-chat-page">
<header><a href="index.php">← กลับ EIS-DOCS</a><h1>แชท AI</h1><p>ถามตอบ ช่วยเขียน และสรุปข้อความ</p></header>
<p class="ai-chat-note">ห้องนี้ใช้เฉพาะข้อความที่คุณพิมพ์ หากต้องการให้ AI อ่าน PDF ให้เปิดเอกสารในเมนูตรวจสอบเอกสาร ข้อความที่ส่งจะประมวลผลผ่าน Gemini</p>
<div class="ai-chat-toolbar"><span id="chat-status" role="status">กำลังโหลดบทสนทนา…</span><button type="button" id="chat-reset">เริ่มบทสนทนาใหม่</button></div>
<section id="chat-log" class="ai-chat-log" role="log" aria-label="บทสนทนากับ AI" aria-live="polite"></section>
<div class="ai-chat-examples" aria-label="ตัวอย่างคำถาม"><button type="button" data-example="ช่วยร่างอีเมลทางการเพื่อขอข้อมูลเพิ่มเติม โดยถามรายละเอียดที่จำเป็นจากฉันก่อน">ร่างอีเมล</button><button type="button" data-example="ช่วยสรุปข้อความที่ฉันจะส่งต่อไปเป็นประเด็นสำคัญและรายการที่ต้องดำเนินการ">สรุปข้อความ</button><button type="button" data-example="ช่วยปรับข้อความที่ฉันจะส่งต่อไปให้เป็นภาษาไทยทางการ โดยคงความหมายเดิม">ปรับภาษา</button></div>
<form id="chat-form"><label for="chat-question">ข้อความของคุณ</label><textarea id="chat-question" rows="4" maxlength="2000" required placeholder="พิมพ์คำถามหรือข้อความที่ต้องการให้ช่วย…"></textarea><div class="ai-chat-submit"><small>จำบริบท 4 คู่ถามตอบล่าสุดภายใน 1 ชั่วโมง · โปรดตรวจทานคำตอบก่อนใช้</small><button id="chat-send" type="submit" disabled>ส่งข้อความ</button></div></form>
</main><script src="ai-chat.js?v=20261221-chat-reset-cancel"></script></body></html>
