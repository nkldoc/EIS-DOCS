# AI ตรวจเอกสารและยืนยันอีเมล — 21 ธันวาคม 2026

## สิ่งที่เปลี่ยน

มีเมนู `แชท AI` แยกที่ `docMain/ai-chat.php` สำหรับถามตอบทั่วไปโดยไม่ต้องเลือก PDF ใช้ login/CSRF เดิมและบริบท 4 คู่ถามตอบ/1 ชั่วโมง แยกจากบริบทตรวจเอกสาร ปุ่มเริ่มบทสนทนาใหม่ล้างเฉพาะบริบทแชท ไม่ล้าง rate limit ต้อง deploy `ai-chat.php`, `ai-chat.js`, `ai-chat.css`, `index.html`, `DocumentAssistant.php` และ `document-assistant.php` พร้อมกัน หน้านี้ไม่ดึงเอกสาร/ฐานข้อมูลโดยอัตโนมัติและยังต้องใช้ Gemini key/model ที่ตั้งไว้

ปุ่มเดิมเรียก `/pdf/ai-review` แต่ Java servlet ไม่มี route นี้ จึงได้ 404 เพิ่ม `docMain/document-assistant.php` เป็น endpoint ที่ตรวจ login, CSRF และสิทธิ์ DOCS_HDR/DOCS_DTL ก่อนอ่าน PDF ผ่าน Java ภายในเครื่อง หน้าใหม่เรียก PHP โดยตรง และ web.config มี alias สำหรับ URL AI เดิมด้วย ต้อง deploy PHP/JS/HTML พร้อมกัน; route alias ไม่ทำให้ client เก่าที่ไม่ส่ง CSRF และ docs_id ใช้งานได้

ผู้ใช้ถามต่อได้โดยแนบ PDF ปัจจุบันจริงทุกครั้ง พร้อมประวัติไม่เกิน 4 คู่ถามตอบ ถ้า PDF เปลี่ยนจะเริ่มบริบทใหม่ ปุ่มสรุปแยกจากถามคำถาม และไม่มีการแก้เอกสาร/อนุมัติ/ลงนามอัตโนมัติ ไฟล์ PDF จำกัด 10 MB; PDF ใหญ่กว่านี้ต้องลดขนาดก่อน

อีเมลอ่านจาก dc_emp ผ่านบัญชีผู้ใช้ที่ login บน server เท่านั้น ไม่ใช้ผู้รับจาก request ยืนยัน OTP ก่อนส่งสรุป ไม่อนุญาตให้ส่งหรือยืนยันขณะสวมสิทธิ์ ผู้ใช้ต้องกลับบัญชีจริงก่อน การส่งเมลต้องกดปุ่มยืนยันเอง

## บริการที่ต้องเตรียม (ยังไม่มีในสภาพแวดล้อมตอนทำงาน)

1. Gemini API account/key และ model ที่บัญชีนั้นมีสิทธิ์ใช้งาน รองรับ PDF และ generateContent ต้องมี quota/billing ตามผู้ให้บริการ เก็บ key เฉพาะ server ใช้แนวทาง [Gemini document processing](https://ai.google.dev/gemini-api/docs/document-processing) และ [generateContent API](https://ai.google.dev/api/generate-content)
2. SMTP relay หรือ SMTP account ที่ส่งเมลจากองค์กรได้ ใช้ STARTTLS หรือ TLS พร้อมชื่อผู้ส่งที่ได้รับอนุญาต ตั้งค่า DNS/ผู้ส่งตามระบบอีเมลขององค์กร การที่ SMTP รับข้อความแล้วไม่ยืนยันว่าจะถึง inbox ต้องทดสอบ spam/quarantine ด้วย
3. PHP cURL ที่รองรับ HTTPS และ SMTP, SQLSRV, CA certificates ที่ถูกต้อง และให้ IIS account อ่าน config/เขียน private state ได้ ไม่ปิด TLS verification

## ตั้งค่าบนแต่ละ environment

ไฟล์ versioned คือ `app/config/assistant.php` ซึ่งอ่าน runtime dev/production เดิมของระบบ ไม่มี key/password ในไฟล์นี้ ตัวแปรที่ต้องตั้งในสภาพแวดล้อม PHP/FastCGI จริง:

| Variable | ค่า |
|---|---|
| `GEMINI_API_KEY` | API key จากบริการ Gemini |
| `EIS_DOCS_AI_MODEL` | model ID ที่เปิดใช้ในบัญชีจริง ไม่มีการเดาค่า default |
| `EIS_DOCS_SMTP_HOST` | hostname ของ SMTP |
| `EIS_DOCS_SMTP_PORT` | 587 สำหรับ STARTTLS หรือค่าที่ผู้ให้บริการระบุ |
| `EIS_DOCS_SMTP_SECURITY` | `starttls` หรือ `tls` (TLS โดยตรง เช่น 465) |
| `EIS_DOCS_SMTP_USER` | SMTP user ถ้า relay ต้องยืนยันตัวตน |
| `EIS_DOCS_SMTP_PASSWORD` | SMTP password/app password ตามผู้ให้บริการ |
| `EIS_DOCS_MAIL_FROM` | อีเมลผู้ส่งที่ได้รับอนุญาต |

ตั้งผ่านผู้ดูแล server; ไม่ส่ง key/password ผ่านแชต, Git หรือ browser และไม่ dump environment ทั้งชุด การตั้งใน PowerShell ปัจจุบันอย่างเดียวไม่ส่งต่อไปยัง IIS worker ที่รันอยู่แล้ว ต้องตั้งที่ PHP/FastCGI/App Pool จริงและเริ่ม worker ใหม่ตามขั้น deployment

ถ้าใช้ private config แทน environment ให้ตั้ง `EIS_DOCS_ASSISTANT_CONFIG` ไปยัง PHP file นอก web root (ไฟล์ local ต้องไม่เข้า Git):

```php
<?php
$config = require 'D:/EIS-DOCS/app/config/assistant.php';
// ตั้งค่าจริงด้วยผู้ดูแลเฉพาะในไฟล์ private นี้
// $config['api_key'] = ...;
// $config['model'] = ...;
// $config['smtp_host'] = ...;
// $config['smtp_user'] = ...;
// $config['smtp_password'] = ...;
// $config['mail_from'] = ...;
return $config;
```

Dev และ production ใช้ credentials และพื้นที่ข้อมูลแยกกัน State เริ่มต้นอยู่ `storage/assistant/local` หรือ `storage/assistant/production` นอกเว็บ มีประวัติ PDF/คำถาม/คำตอบและ OTP hash ต้องจำกัด NTFS เฉพาะบัญชีบริการ/ผู้ดูแล ไม่แชร์โฟลเดอร์นี้ออกเว็บ เก็บเฉพาะ 5 เอกสารล่าสุดต่อ login ประวัติใช้ได้ 1 ชั่วโมง ไฟล์ที่หมดอายุยังอยู่บนดิสก์และต้องมีนโยบายล้างตาม retention ขององค์กร (โค้ดไม่ลบอัตโนมัติ)

OTP ใช้ได้ 10 นาที ทดลองได้ 5 ครั้ง ขอใหม่ได้ทุก 60 วินาที สูงสุด 5 ครั้ง/ชั่วโมงต่อ login การยืนยันใช้ส่งสรุปได้ 30 นาที ผูกกับ user/session/email ปัจจุบัน เปลี่ยนอีเมลต้องยืนยันใหม่ สรุปที่ส่งต้องเป็นผลจาก server และตรงกับ hash ของ PDF ปัจจุบัน ห้ามแนบ OTP hash หรือข้อมูล state ลงรายงานสาธารณะ

คำขออ่าน PDF/AI/SMTP ปล่อย PHP session lock แล้ว งาน AI จองสถานะ pending แยกแชท/เอกสารด้วย lease 180 วินาที จากนั้นปล่อย private state lock ระหว่างอ่าน PDF/รอ Gemini ทำให้สถานะและประวัติอ่านได้โดยไม่รอ AI เมื่อจบจะ merge เฉพาะบริบทที่เกี่ยวข้องเพื่อไม่ทับการยืนยันอีเมลที่เกิดพร้อมกัน หน้าแชทติดตามผล pending โดยไม่ส่งคำถามซ้ำ SMTP ยังใช้ state lock ระหว่างส่งเพื่อกัน OTP/อีเมลซ้ำ พอร์ต/timeout IIS FastCGI ต้องรองรับ endpoint ที่อาจใช้เวลารวมถึง 150 วินาที; ไม่เพิ่ม timeout ทั้งระบบโดยไม่ตรวจค่าปัจจุบัน

## ตรวจและ deploy

1. Deploy `app/config/assistant.php`, `app/src/DocumentAssistant.php`, `app/src/AssistantEmail.php`, `app/public/docMain/document-assistant.php`, `document-assistant.js`, `profile-email.js`, `signature-pad.html`, `app.js`, `index.html` และ `app/public/web.config` ตรวจ IIS inheritance ตามขั้น deployment เดิม ไม่ต้อง SQL migration
2. รันจาก checkout บน server ด้วย environment จริง: `C:\PHP\php.exe scripts\Check-DocumentAssistant.php` ไม่แสดง secret ไม่เรียก AI/SMTP ผล CLI ไม่แทนการตรวจผ่าน IIS
3. Login บัญชีผู้ใช้จริง เปิดโปรไฟล์ บันทึกอีเมลของตน กดส่ง OTP ตรวจว่าได้รับจริง ใส่รหัสและตรวจสถานะยืนยัน
4. เปิดเอกสารที่ตนมีสิทธิ์ในหน้าตรวจสอบ กดถามคำถามจาก PDF ถามต่อ สรุปจุดแก้ไข ตรวจเลขหน้าและข้อความกับ PDF เอง
5. กดส่งสรุป ตรวจว่าผู้รับตรงโปรไฟล์และได้รับเนื้อหาสรุปจริง เปลี่ยนอีเมลต้องส่งไม่ได้จนยืนยันใหม่ เอกสารเปลี่ยนต้องสรุปใหม่ ผู้ไม่มีสิทธิ์เข้าถึงเอกสารต้องถูกปฏิเสธ
6. ตรวจ request ไม่มี API key/SMTP password/OTP hash ใน response และการเปิดเมนูอื่นไม่รอ session ระหว่าง AI ทำงาน

## ตรวจใน development ที่ทำได้โดยไม่ใช้บริการภายนอก

```powershell
php -n scripts/Test-DocumentAssistant.php
php -n scripts/Test-DocumentAssistantEndpoint.php
node --check app/public/docMain/document-assistant.js
```

Test-ProfileEmail.php เป็น SQL integration test ที่แก้ข้อมูลใน transaction แล้ว rollback ต้องมี local config/SQL Server จึงไม่รันเป็นส่วนของชุดจำลองนี้ การทดสอบ AI/OTP ใช้ fake generator/mailer และ SQL stubs ไม่ได้ยืนยันว่า Gemini/SMTP พร้อมใช้งานจริง
