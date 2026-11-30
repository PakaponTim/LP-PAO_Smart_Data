# คู่มือการพัฒนาฟีเจอร์ (Dev) และการอัปเดตขึ้นระบบจริง (Production)
**โครงการ**: LP-PAO Smart Data — ศูนย์ข้อมูลสาธารณะและระบบรายงานผู้บริหาร อบจ.ลำปาง  
**Production URL**: https://service.lp-pao.go.th/service1/

---

## ภาพรวมสถาปัตยกรรมแยกเครื่อง Dev กับ Production (แนวทางที่ 1)

ระบบทำงานแยกอิสระจากกัน 100% เพื่อให้แก้ไขทดสอบโค้ดบนเครื่องส่วนตัวได้อย่างอิสระโดยไม่กระทบผู้บริหารและประชาชนที่ใช้งานอยู่บน Server จริง

- **เครื่อง Dev ของคุณ (Windows)**: รันบนพอร์ต `7000` (`http://127.0.0.1:7000`) คู่กับฐานข้อมูลจำลอง `connect01` / `lp_pao_smart_data`
- **เครื่อง Production จริง (Ubuntu + Nginx + PHP 8.3)**: รันที่ `/home/service1/public_html` (`https://service.lp-pao.go.th/service1/`) คู่กับฐานข้อมูล `service1_db` และเก็บข้อมูลสดเองทุก 30 นาทีผ่าน Linux Crontab ตลอด 24 ชม. (ปิดคอมที่บ้านได้ตลอดเวลา)

---

## ส่วนที่ 1: เวลาจะ Dev เพิ่มฟีเจอร์ ต้องใช้ตัวไหน และทำอย่างไร?

### 1.1 เลือกใช้พอร์ตให้ถูกตัว
- **Port `7000` (PHP Server)**: **ใช้ตัวนี้ตัวเดียวในการ Dev** (จำลองการทำงานตรงกับ Production 100%)
- **Port `3000` (`server.js` Node เดิม)**: **เลิกใช้ถาวร (ไม่ต้องเปิด)**

### 1.2 ขั้นตอนเปิด-ปิดระบบตอนนั่งทำงาน Dev
1. **ก่อนเริ่มเขียนโค้ด**:
   - เปิด **Laragon** แล้วกด Start เฉพาะ **MySQL**
   - ดับเบิลคลิก `d:\LP-PAO_Smart_Data\start_php_7000.bat` เพื่อเปิดเว็บจำลองที่ `http://127.0.0.1:7000`
   - *(หากต้องการทดสอบ GPS บนมือถือผ่าน HTTPS ให้ดับเบิลคลิก `start_all_3_services.bat` แทน)*
2. **เมื่อเขียนโค้ดเสร็จ เลิกงาน**:
   - ดับเบิลคลิก `d:\LP-PAO_Smart_Data\stop_all_3_services.bat` เพื่อปิดพอร์ต `7000`

### 1.3 แผนผังไฟล์: อยากแก้ส่วนไหน ต้องเปิดไฟล์อะไร?
เวลาแก้ไขโค้ด **ให้แก้ที่โฟลเดอร์หลัก (`d:\LP-PAO_Smart_Data\`) เสมอ**:
- **หน้าแรกสำหรับประชาชน**: `public.html`
- **หน้าแดชบอร์ดผู้บริหาร / Admin**: `index.html`, `js/index-3.js`, `js/index-4.js`
- **หน้าจอมือถือแบบย่อ**: `mobile.html`
- **หน้าเข้าสู่ระบบ / จัดการบัญชี / ตั้งค่าแจ้งเตือน**: `login.html`, `accounts.html`, `notification.html`
- **ตกแต่ง CSS**: โฟลเดอร์ `css/` (`index-2.css`, `ux-motion.css`)
- **หน้าแรกเมื่อเข้า `/service1/`**: `index.php`
- **API หลังบ้าน & API สาธารณะ**: `php_server/api.php`, `php_server/public_api.php`
- **ตัวดึงข้อมูล น้ำ / ฝน / อ่าง / PM2.5 / Traffy**: `php_server/collectors_direct.php`, `php_server/collectors_transform.php`
- **ตัวออกรายงานผู้บริหาร Word / PDF**: `php_server/executive_report.php`, `report_generator_service.js`
- **ตั้งค่าฐานข้อมูลและโครงสร้างตาราง**: `php_server/config.php`, `php_server/build_safe_sql.php`

> **สำคัญ**: พอร์ต `7000` อ่านไฟล์หน้าเว็บจากโฟลเดอร์ `backend_ui\` ดังนั้นหลังแก้ไฟล์ HTML/JS/CSS ที่โฟลเดอร์หลักเสร็จ ให้รันสคริปต์ `build_prod_release.ps1` ด้านล่าง 1 ครั้งเพื่อซิงค์ไฟล์เข้า `backend_ui\` แล้วกด `Ctrl + F5` บนเบราว์เซอร์เพื่อดูผล

---

## ส่วนที่ 2: เวลาเทสต์ผ่านแล้ว จะอัปเดตขึ้น Production (`prd`) ต้องทำอย่างไร?

### ขั้นตอนที่ 1: รันคำสั่งแพ็กไฟล์และตรวจความถูกต้อง (1 คำสั่งจบ)
```powershell
powershell -ExecutionPolicy Bypass -File d:\LP-PAO_Smart_Data\scripts\build_prod_release.ps1
```
สคริปต์จะซิงค์ `backend_ui\`, เช็ก PHP Syntax ทุกไฟล์, และสร้างไฟล์พร้อมขึ้น Server แบบ Zero-Collision ไว้ที่ `d:\LP-PAO_Smart_Data\deploy_server\LP-PAO_Smart_Data\`

### ขั้นตอนที่ 2: อัปโหลดขึ้น Server จริงผ่าน FileZilla (SFTP)
1. เชื่อมต่อ SFTP: Host `serrmt.lp-pao.go.th` | Port `2222` | User `service1`
2. **ฝั่งซ้าย (เครื่องคุณ)**: เปิดโฟลเดอร์ `d:\LP-PAO_Smart_Data\deploy_server\LP-PAO_Smart_Data\` เท่านั้น
3. **ฝั่งขวา (Server จริง)**: เปิดโฟลเดอร์ `/home/service1/public_html`
4. ลากเฉพาะไฟล์ที่แก้ (หรือไฟล์ทั้งหมด **ยกเว้นโฟลเดอร์ `runtime` และ `cloud_snapshots`**) ไปวางทับ (Overwrite)
   - **ห้าม** ลากไฟล์จาก `d:\LP-PAO_Smart_Data\` ตัวนอกสุดขึ้น Server โดยตรง
   - **ห้าม** ลบหรือเขียนทับโฟลเดอร์ `/home/service1/public_html/runtime` บน Server เด็ดขาด

### ขั้นตอนที่ 3: เฉพาะกรณีเพิ่มตาราง/คอลัมน์ใหม่ในฐานข้อมูล
- ถ้าแก้แค่ UI / กราฟ / API ทั่วไป **ไม่ต้องทำอะไรกับฐานข้อมูล**
- ถ้ามีการเพิ่มตาราง/คอลัมน์ใหม่ ให้คลิกขวา `service1_db` ใน Navicat → `Execute SQL File...` → รัน `d:\LP-PAO_Smart_Data\deploy_server\sql\01_schema_safe_service1_db.sql` (Encoding `65001 UTF-8`)

### ขั้นตอนที่ 4: ตรวจรับบนเว็บจริง (กด `Ctrl + F5`)
1. หน้าประชาชน: https://service.lp-pao.go.th/service1/
2. สถานะระบบ: https://service.lp-pao.go.th/service1/endpoint.php?r=/api/health (`httpCode: 200`, `connected: true`)
3. หน้าผู้บริหาร: https://service.lp-pao.go.th/service1/login.html

---

## ส่วนที่ 3: อัปโหลดขึ้น Production อัตโนมัติในคลิกเดียว (ไม่ต้องลาก FileZilla)

1. ดับเบิลคลิกไฟล์ `d:\LP-PAO_Smart_Data\deploy_to_prod.bat` (หรือรัน `powershell -ExecutionPolicy Bypass -File d:\LP-PAO_Smart_Data\scripts\deploy_to_prod_ssh.ps1`)
2. กรอกรหัสผ่าน SSH ของ `service1@serrmt.lp-pao.go.th` เมื่อหน้าต่างถาม (ไม่เก็บรหัสผ่านลงไฟล์ใดๆ บนเครื่อง)
3. สคริปต์จะซิงค์ `backend_ui\`, เช็ก PHP Syntax, เก็บสำเนาย้อนหลังไว้ใน `deploy_server\releases_history\`, อัปโหลดผ่าน SCP พอร์ต `2222`, แตกเฉพาะไฟล์โค้ดโดยไม่แตะ `runtime/` หรือ `cloud_snapshots/`, ล็อกสิทธิ์ `chmod 700` และตรวจ `/api/health` ให้อัตโนมัติจนขึ้น `DEPLOY SUCCESSFUL 100%!`

---

## ส่วนที่ 4: ย้อนกลับเวอร์ชันโค้ดฉุกเฉินภายใน 30 วินาที (Emergency Code Rollback)

ระบบเก็บสำเนา ZIP ย้อนหลัง 5 เวอร์ชันล่าสุดไว้ใน `d:\LP-PAO_Smart_Data\deploy_server\releases_history\` อัตโนมัติ สั่งย้อนกลับได้ทันทีด้วยคำสั่ง:

```powershell
Get-ChildItem d:\LP-PAO_Smart_Data\deploy_server\releases_history
powershell -ExecutionPolicy Bypass -File d:\LP-PAO_Smart_Data\scripts\deploy_to_prod_ssh.ps1 -RollbackZip "d:\LP-PAO_Smart_Data\deploy_server\releases_history\release_YYYYMMDD_HHMMSS.zip"
```

---

## ส่วนที่ 5: สำรองและกู้คืนฐานข้อมูลฉุกเฉิน (Database Backup & Disaster Recovery)

### 5.1 การสำรองฐานข้อมูล (Backup)
- **อัตโนมัติบน Server**: ระบบสำรองฐานข้อมูลเข้ารหัสเก็บไว้ใน `/home/service1/public_html/runtime/php_7000/backups/` (สั่งสำรองเพิ่มหรือถอดรหัสผ่านหน้า `server_setup.php` หลังล็อกอิน Admin)
- **ผ่าน Navicat (แนะนำเดือนละครั้งหรือก่อนปรับโครงสร้างใหญ่)**: คลิกขวา `service1_db` -> `Dump SQL File...` -> `Structure and Data...` เก็บไว้ในเครื่องคุณ

### 5.2 การกู้คืนฉุกเฉิน (Restore)
- **ซ่อมเฉพาะตาราง/คอลัมน์ที่หาย (ไม่ลบข้อมูลเดิม)**: คลิกขวา `service1_db` ใน Navicat -> `Execute SQL File...` -> รัน `d:\LP-PAO_Smart_Data\deploy_server\sql\01_schema_safe_service1_db.sql`
- **กู้คืนทั้งก้อนหรือย้าย Server ใหม่**:
  1. คลิกขวา `service1_db` ใน Navicat -> `Execute SQL File...` เลือกไฟล์ `.sql` ที่ Dump เก็บไว้
  2. ดับเบิลคลิก `d:\LP-PAO_Smart_Data\deploy_to_prod.bat` เพื่อส่งโค้ดขึ้น `/home/service1/public_html/`
  3. (กรณีเปลี่ยนเครื่องใหม่) เข้า `/server_setup.php` ผูก DB และตั้ง Linux Crontab: `*/30 * * * * /usr/bin/php /home/service1/public_html/cron.php >> /home/service1/tmp/cron.log 2>&1`

