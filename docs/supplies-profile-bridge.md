# เชื่อมโปรไฟล์ Supplies และ EIS-DOCS

เมนู Supplies → ข้อมูลส่วนตัว → ตั้งค่าส่วนตัว เปิดหน้าต่าง modal และโปรไฟล์กลาง EIS-DOCS รูปแบบเดียวกับโปรไฟล์เดิม ไม่มีการคัดลอกอีเมลหรือ PIN ไปสร้างข้อมูลอีกชุด

## ข้อมูลที่ใช้ร่วมกัน

- Template เดียว: `app/templates/profile-card.html` ใช้ทั้ง EIS-DOCS index และหน้าเชื่อมโปรไฟล์
- JavaScript/CSS ชุดเดียวที่ EIS-DOCS: profile-email, profile-pin, document-assistant และ pin-ui
- บัญชีกลาง: จับคู่ username ของบัญชี Supplies กับ dc_user กลางบน server ไม่ถือว่าเลข user_id ของสองระบบตรงกัน
- อีเมล, คำขอปลดล็อก, PIN และ PIN version ใช้ตารางกลางเดิม รวม migration 023 ที่ติดตั้งแล้ว การยืนยัน OTP ยังผูกกับ session และ email version ตามเดิม
- การแก้อีเมล/PIN หลังบันทึกต้องให้ Admin อนุมัติ ใช้สิทธิ์ได้หนึ่งครั้ง ไม่สร้างช่องทางข้ามการปลดล็อก

## การเข้าสู่ระบบและข้อจำกัด

Supplies ออก ticket อายุ 60 วินาทีจาก session จริงหลังตรวจ CSRF และจับคู่บัญชีกลาง ใช้ `supplies.secret` ที่ตั้งไว้กับ Messenger ลงนามแบบแยก purpose จาก token แชท EIS-DOCS ตรวจลายเซ็น, environment, origin, expiry และป้องกัน replay ก่อนออก session สำหรับโปรไฟล์อายุ 15 นาที

Session โปรไฟล์แยก cookie/path `/eis-docs/profile/` จาก EIS-DOCS หลัก ไม่สลับผู้ใช้ที่กำลังเปิด EIS-DOCS และไม่ให้สิทธิ์อ่านเอกสารหรือเรียก AI ผ่าน bridge นี้ ตรวจบัญชีกลางยังเปิดใช้งานทุก request และตรวจ source-session revocation ใน private presence directory หาก Messenger revocation ถูกเปิดใช้งาน การหมดอายุ 15 นาทีไม่ต่ออัตโนมัติ ให้ปิดและเปิดเมนูใหม่

หน้าโปรไฟล์ EIS-DOCS ปกติใช้ `profile-email.php` และ `document-assistant.php`; หน้า Bridge กำหนด `api.php?kind=email` และ `api.php?kind=assistant` ผ่าน `EISProfileEndpoints` ทั้งสองหน้าใช้โค้ด UI ชุดเดียว แต่ OTP และสิทธิ์ยืนยันแยกตาม session การยืนยันใน Bridge ไม่ได้อนุญาตส่งสรุปจาก session EIS-DOCS และกลับกัน ต้องขอ/กรอกรหัสในช่องทางที่ต้องการใช้งาน

ขณะสวมสิทธิ์ใน Supplies จะปฏิเสธการออก ticket ให้กลับบัญชีจริงก่อน Session โปรไฟล์นี้ไม่ใช่การยืนยันอีเมลแทนบุคคลอื่น

Production ยอมให้ frame เฉพาะ `https://eis.nmu.ac.th` ส่วน dev ใช้ origin ที่ระบุไว้ใน `profile/bootstrap.php` **web.config ยกเลิก X-Frame-Options เฉพาะโฟลเดอร์ profile** แล้วจำกัดด้วย CSP frame-ancestors ที่ PHP ส่ง ไม่เปลี่ยน SAMEORIGIN ของ EIS-DOCS ส่วนอื่น Browser ต้องยอมรับ session cookie ของสอง subdomains

## Deploy บนสอง server

ทำในช่วง maintenance สั้น ๆ สำรองไฟล์เดิมก่อน และนำขึ้นครบชุด ห้ามคัดลอก UserPin/ProfileEmail โดยไม่คัดลอก ProfileContext.php ด้วย เพราะจะทำให้ endpoint เดิมตอบ 500

### .6 EIS-DOCS

- `app/src/ProfileContext.php`, `ProfileBridgeTicket.php`, `ProfileEmail.php`, `UserPin.php`
- `app/templates/profile-card.html`
- ทั้งโฟลเดอร์ `app/public/profile/` (bootstrap.php, api.php, index.php, web.config)
- `app/public/docMain/index.php`, `index.html`, `profile-email.js`, `profile-pin.js`, `document-assistant.js`
- คง `AssistantEmail.php`, `DocumentAssistant.php`, PIN/email-lock migration และ SMTP config ที่ใช้งานอยู่แล้ว

### .2 Supplies

- `public/supplies/conf/presence/ProfileBridge.php`, `ProfileBridgeTicket.php`
- `public/supplies/access/profile-settings.php`
- `public/supplies/js/profile-launcher.js`, `show_nat.js`
- `public/supplies/index.php`

ให้ PHP .2 อ่าน supplies.secret ที่ตรงกับ .6 ได้ ใช้ private presence config เดิม ไม่ใส่ secret ใน Git/HTML/URL และไม่สร้าง key ใหม่ทับชุดเดิม .6 ต้องเขียน private assistant state/session directory ได้ ทั้งสอง server ต้องมีเวลาตรงกัน (ticket ใช้ได้ 60 วินาที)

Production ส่งไป `https://doc-eis.nmu.ac.th/eis-docs/profile/index.php` ส่วน dev ส่งไป `/eis-docs/profile/index.php` บน origin เดียวกัน ไม่ต้องเพิ่ม root rewrite rule หรือ SQL migration ใหม่สำหรับ bridge หาก OPcache ไม่ตรวจเวลาไฟล์ ให้ recycle เฉพาะ pool ที่เกี่ยวข้องตามขั้น deployment เดิม

## ตรวจสอบ

```powershell
# .2 source checkout: no live DB/network
php -n tests/supplies-profile-bridge-test.php
node tests/supplies-profile-launcher-test.cjs
# .6 source checkout: no live DB/network
php -n scripts/Test-ProfileBridge.php
php -n scripts/Test-ProfileEmail.php
php -n scripts/test-pin-impersonation.php
```

Browser acceptance: login Supplies ด้วยบัญชีทดสอบจริง → เปิดตั้งค่าส่วนตัว → ตรวจชื่อบัญชีกลางให้ตรง → ตรวจอีเมล/PIN เดิม → ขอปลดล็อก → Admin อนุมัติใน EIS-DOCS → เปิดโปรไฟล์ใหม่และบันทึกครั้งเดียว → ตรวจอีกโปรแกรมเห็นข้อมูลเดียวกัน ทดสอบ OTP ด้วยอีเมลที่รับได้จริง ห้ามใช้บัญชี/ข้อมูลพนักงานจริงเพื่อทดสอบเปลี่ยนอีเมลโดยไม่ตั้งใจ

## กรณียืนยัน OTP ได้ HTTP 500

แยกจาก Gemini 503: ดู request ที่ล้มเหลวว่าเป็น `docMain/document-assistant.php` หรือ `profile/api.php?kind=assistant` ตรวจ log เวลาเดียวกันใน storage/logs/php-error.log และ PHP lint ก่อนเปลี่ยน SMTP/AI key ไฟล์ขาด, migration/permission หรือ JSON/state เสียอาจให้ 500 ได้ โค้ด log แสดงเฉพาะชื่อคลาสและไฟล์/บรรทัดสำหรับ bridge ไม่บันทึก OTP/key/password
