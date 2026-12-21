# โปรไฟล์: ล็อกอีเมลหลังบันทึก และปลดล็อกโดย Admin

กล่องยืนยัน OTP ใช้ `pin-card`, `pin-card-heading`, `pin-input` และรูปแบบปุ่มเดียวกับ PIN ปุ่มและช่อง OTP เรียงแยกแถวให้ใช้งานบนมือถือได้ ไม่แสดงเป็น browser-default controls แบบเดิม

## พฤติกรรม

- ยังไม่มีอีเมล: บันทึกครั้งแรกได้ แล้วล็อกทันที
- มีอีเมลแล้ว รวมข้อมูลเดิมก่อน deploy: อ่านได้ แต่แก้ไม่ได้ แม้เรียก API โดยตรง
- ผู้ใช้กด “ขอปลดล็อกอีเมล”: ส่งคำขอและ notification ถึง Admin คำขอซ้ำไม่สร้างรายการซ้ำ
- Admin บัญชีจริงตรวจเจ้าของบัญชีในเมนู “คำขอปลดล็อกอีเมล” แล้วอนุมัติ ผู้ใช้จะได้รับ notification และแก้ได้หนึ่งครั้ง
- บันทึกใหม่สำเร็จ: ใช้สิทธิ์ปลดล็อกแล้วล็อกกลับ การอนุมัติเดิมใช้ซ้ำไม่ได้
- การสวมสิทธิ์ไม่สามารถขอปลดล็อก/อนุมัติแทนได้ Admin ที่สวมสิทธิ์ยังตั้งอีเมลครั้งแรกหรือใช้สิทธิ์ที่อนุมัติไว้แล้วได้ เช่นเดียวกับ PIN แต่ไม่ข้ามการล็อกของอีเมลที่มีอยู่
- มี version ต่อพนักงานร่วมกับอีเมลจริงจาก NMU_DATACENTER ทำให้ OTP และการยืนยันเก่าของทุก login ใช้ไม่ได้หลังแก้ไข แม้เปลี่ยนอีเมลกลับเป็นที่อยู่เดิม
- การเปลี่ยนอีเมลและใช้ grant ทำใน transaction เดียว จับ lock พนักงานก่อนตรวจสิทธิ์/บันทึก บันทึกไม่สำเร็จจะไม่ใช้สิทธิ์อนุมัติ

## ก่อน Deploy

ให้ DBA ตรวจและรัน `database/EIS_DOCS/023_20261221_profile_email_lock.sql` บน EIS_DOCS **ก่อนเปลี่ยน endpoint** สคริปต์สร้างตารางคำขอ, version และ notification reference ไม่เปลี่ยนอีเมลเดิม ต้องมี migration 016/019 และสิทธิ์ UPDATE คอลัมน์ c_email ที่ใช้อยู่เดิมด้วย ชื่อ principal `eis_docs_app` ต้องตรงกับการติดตั้งจริง

การสร้างไฟล์ migration ในงานนี้ไม่ได้รัน schema บน production ระบบเลือก fail closed ถ้าตารางหรือสิทธิ์ยังไม่พร้อม

ไฟล์ deploy:

- `app/src/ProfileEmail.php`, `DocumentAssistant.php`, `AssistantEmail.php`
- `app/public/docMain/profile-email.php`, `profile-email.js`, `document-assistant.php`, `document-assistant.js`
- `app/public/docMain/admin-email-requests.php`, `index.php`, `index.html`, `app.js`, `signature-pad.html`, `pin-ui.css`

นำขึ้นพร้อมกันเพื่อไม่ให้ client เก่าพยายามแก้อีเมลที่ถูกล็อก จากนั้น Ctrl+F5 ไม่ต้องเปลี่ยน API key/SMTP credentials

## ตรวจสอบ

```powershell
php -n scripts/Test-ProfileEmail.php
php -n scripts/Test-ProfileEmailEndpoint.php
node scripts/test-profile-email-lock.cjs
php -n scripts/Test-DocumentAssistant.php
php -n scripts/Test-DocumentAssistantEndpoint.php
```

ทุกชุดใช้ SQL stubs/fake mailer ไม่แก้ dc_emp จริง ตัว Test-ProfileEmail เดิมที่ครอบ live transaction ถูกเปลี่ยนเป็น isolated test เพราะ endpoint ใหม่ควบคุม transaction ข้ามฐานข้อมูลเอง ยังต้องตรวจด้วยบัญชีจริงบน staging หลังติดตั้ง migration: first save, existing-email lock, request/approve, one-time edit, notification และ OTP ที่หมดสิทธิ์หลังเปลี่ยนอีเมล
