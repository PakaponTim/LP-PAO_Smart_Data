<?php
// Builds a clean, Zero-Collision Server package inside deploy_server/LP-PAO_Smart_Data/
// plus LP-PAO_Smart_Data_Server_Deploy.zip (excludes node_modules, runtime secrets/configs,
// root config.json / domain_config.json / .env, cloud_snapshots data, scratch, .git)
// so re-uploading updates to Production Server NEVER overwrites live server settings or DB config!

$root = dirname(__DIR__);
$deployBase = $root . DIRECTORY_SEPARATOR . 'deploy_server';
$targetDir = $deployBase . DIRECTORY_SEPARATOR . 'LP-PAO_Smart_Data';
$zipPath = $deployBase . DIRECTORY_SEPARATOR . 'LP-PAO_Smart_Data_Server_Deploy.zip';

function rm_dir_recursive(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $p = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($p)) {
            rm_dir_recursive($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

function copy_dir_recursive(string $src, string $dst): int {
    $count = 0;
    if (!is_dir($dst)) @mkdir($dst, 0777, true);
    $items = scandir($src);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $s = $src . DIRECTORY_SEPARATOR . $item;
        $d = $dst . DIRECTORY_SEPARATOR . $item;
        if (is_dir($s)) {
            $count += copy_dir_recursive($s, $d);
        } else {
            copy($s, $d);
            $count++;
        }
    }
    return $count;
}

// Clean target directory first so zero stale or deleted files remain in deploy archive
rm_dir_recursive($targetDir);
@mkdir($targetDir, 0777, true);

$totalFiles = 0;
// Note: cloud_snapshots data is intentionally excluded so re-uploads never overwrite live server snapshots
foreach (['php_server', 'js', 'css', 'report_images'] as $dir) {
    $src = $root . DIRECTORY_SEPARATOR . $dir;
    if (is_dir($src)) {
        $totalFiles += copy_dir_recursive($src, $targetDir . DIRECTORY_SEPARATOR . $dir);
    }
}

// Note: config.json, domain_config.json, and .env are intentionally excluded so re-uploading
// NEVER collides with or overwrites Production Server DB credentials, domains, SMTP, or schedules!
$rootFiles = [
    'index.php', 'index.html', 'control.html', 'notification.html',
    'operations.html', 'accounts.html', 'login.html', 'setup.html', 'guide.html', 'emergency_cloud.html', 'db_compare.html', 'mobile.html', 'public.html',
    'endpoint.php', 'cron.php', 'worker.php', 'server_setup.php',
    'auth-client.js', 'socketio_client.js', 'setup.js', 'accounts.js', 'operations.js',
    'logo_pao.png', 'logo_hii.jpg', 'logo_traffy.png', 'drought_standard.png', 'pm25_standard.png', 'complaints_standard.png',
    '.htaccess'
];

// Protect sensitive runtime & snapshot directories cleanly with zero live secret/state files
$htRule = "<Files \"*\">\n  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n</Files>\n";
foreach (['runtime', 'runtime' . DIRECTORY_SEPARATOR . 'php_7000', 'cloud_snapshots'] as $protectedSub) {
    $dirPath = $targetDir . DIRECTORY_SEPARATOR . $protectedSub;
    if (!is_dir($dirPath)) @mkdir($dirPath, 0777, true);
    file_put_contents($dirPath . DIRECTORY_SEPARATOR . '.htaccess', $htRule);
    $totalFiles++;
}

foreach ($rootFiles as $f) {
    $src = $root . DIRECTORY_SEPARATOR . $f;
    if (file_exists($src)) {
        copy($src, $targetDir . DIRECTORY_SEPARATOR . $f);
        $totalFiles++;
    }
}

// Create clean starter templates (NEVER overwrite live config.json / domain_config.json / .env)
$defaultAppConfig = [
    'scheduledTasks' => [
        '00:00','00:30','01:00','01:30','02:00','02:30','03:00','03:30',
        '04:00','04:30','05:00','05:30','06:00','06:30','07:00','07:30',
        '08:00','08:30','09:00','09:30','10:00','10:30','11:00','11:30',
        '12:00','12:30','13:00','13:30','14:00','14:30','15:00','15:30',
        '16:00','16:30','17:00','17:30','18:00','18:30','19:00','19:30',
        '20:00','20:30','21:00','21:30','22:00','22:30','23:00','23:30'
    ],
    'isScheduleActive' => [
        'water' => true,
        'drought' => true,
        'pm25' => true,
        'complaints' => true
    ],
    'notifications' => [
        'enabled' => true,
        'smtp' => [
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'secure' => false,
            'user' => '',
            'pass' => ''
        ],
        'alertActive' => [
            'water' => true,
            'rainfall' => true,
            'drought' => true,
            'pm25' => true,
            'complaints' => true
        ],
        'cooldownMinutes' => 120
    ]
];
file_put_contents(
    $targetDir . DIRECTORY_SEPARATOR . 'config.default.json',
    json_encode($defaultAppConfig, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n"
);
$totalFiles++;

$defaultDomainConfig = [
    'primary_domain' => '',
    'backup_domain' => '',
    'local_dev_url' => 'http://127.0.0.1:7000',
    'extra_allowed_origins' => [],
    'failover_auto_ping_backup' => true,
    'notes' => 'ตั้งค่าโดเมนหลักผ่านหน้า server_setup.php (ระบบจะบันทึกไว้ใน runtime/php_7000/domain_config.json เพื่อไม่ให้ถูกทับเมื่ออัปเดตโค้ดใหม่)'
];
file_put_contents(
    $targetDir . DIRECTORY_SEPARATOR . 'domain_config.default.json',
    json_encode($defaultDomainConfig, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n"
);
$totalFiles++;

file_put_contents($targetDir . DIRECTORY_SEPARATOR . '.env.example',
    "DB_HOST=localhost\nDB_PORT=3306\nDB_USER=service1\nDB_PASS=REPLACE_WITH_PRODUCTION_DB_PASSWORD\nDB_NAME=service1_db\nWATER_PHP_AUTH_ENFORCE=1\nCRON_SECRET=replace_with_random_hex_secret\nDB_BACKUP_ENCRYPTION_KEY=replace_with_backup_aes_passphrase\nGITHUB_SYNC_REPO=PakaponTim/LP-PAO_Smart_Data\nGITHUB_SYNC_BRANCH=main\nPRIMARY_DOMAIN=\nBACKUP_DOMAIN=\n"
);
$totalFiles++;

// Build ZIP if ZipArchive is available
$zipCreated = false;
if (class_exists('ZipArchive')) {
    @unlink($zipPath);
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($targetDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isDir()) continue;
            $full = $file->getPathname();
            $rel = 'LP-PAO_Smart_Data/' . str_replace('\\', '/', substr($full, strlen($targetDir) + 1));
            $zip->addFile($full, $rel);
        }
        $zip->close();
        $zipCreated = true;
    }
}

$zipMb = ($zipCreated && file_exists($zipPath)) ? round(filesize($zipPath) / 1048576, 2) : 0;
echo "Built Zero-Collision Server Package: {$targetDir} ({$totalFiles} files)\n";
echo $zipCreated ? "Built ZIP Archive: {$zipPath} ({$zipMb} MB)\n" : "ZipArchive extension not enabled; folder ready at {$targetDir}\n";

// =========================================================================
// Build Separated Safe Upload Folders (Zero DB/Config Collision)
//   01_SAFE_APP_UPDATE     -> Full app code (UI + PHP), ZERO runtime/DB credentials/configs
//   02_UI_ONLY_NO_DB       -> Pure Frontend UI only (HTML/JS/CSS/Images), ZERO PHP or DB files
//   03_PATCH_CHANGED_ONLY  -> Only files changed since previous release snapshot
// =========================================================================
$safeAppDir   = $deployBase . DIRECTORY_SEPARATOR . '01_SAFE_APP_UPDATE';
$uiOnlyDir    = $deployBase . DIRECTORY_SEPARATOR . '02_UI_ONLY_NO_DB';
$patchOnlyDir = $deployBase . DIRECTORY_SEPARATOR . '03_PATCH_CHANGED_ONLY';
$hashFile     = $deployBase . DIRECTORY_SEPARATOR . '.last_release_hashes.json';

rm_dir_recursive($safeAppDir);
rm_dir_recursive($uiOnlyDir);
rm_dir_recursive($patchOnlyDir);
@mkdir($safeAppDir, 0777, true);
@mkdir($uiOnlyDir, 0777, true);
@mkdir($patchOnlyDir, 0777, true);

$prevHashes = file_exists($hashFile) ? (json_decode((string)file_get_contents($hashFile), true) ?: []) : [];
$currHashes = [];
$safeAppCount = 0;
$uiOnlyCount  = 0;
$patchCount   = 0;

$initialPatchSeed = [
    'index.php',
    'php_server/config.php',
    'php_server/collectors.php',
    'php_server/notifier.php',
    'php_server/github_sync_to_mysql.php',
    'php_server/build_safe_sql.php',
];

$it2 = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($targetDir, RecursiveDirectoryIterator::SKIP_DOTS)
);
foreach ($it2 as $file) {
    if ($file->isDir()) continue;
    $full = $file->getPathname();
    $rel  = str_replace('\\', '/', substr($full, strlen($targetDir) + 1));

    // Never place runtime/, cloud_snapshots/, .env*, or *.default.json inside drag-and-drop safe folders
    if (strpos($rel, 'runtime/') === 0 || strpos($rel, 'cloud_snapshots/') === 0) continue;
    if (in_array($rel, ['.env', '.env.example', 'config.json', 'config.default.json', 'domain_config.json', 'domain_config.default.json'], true)) continue;

    // 01_SAFE_APP_UPDATE (Full code, zero DB credentials or runtime configs)
    $dst1 = $safeAppDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    if (!is_dir(dirname($dst1))) @mkdir(dirname($dst1), 0777, true);
    copy($full, $dst1);
    $safeAppCount++;

    // 02_UI_ONLY_NO_DB (Pure Frontend: zero PHP / zero DB code)
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    $isUiOnly = (strpos($rel, 'php_server/') !== 0) && !in_array($ext, ['php', 'htaccess'], true) && $rel !== '.htaccess';
    if ($isUiOnly) {
        $dst2 = $uiOnlyDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (!is_dir(dirname($dst2))) @mkdir(dirname($dst2), 0777, true);
        copy($full, $dst2);
        $uiOnlyCount++;
    }

    // 03_PATCH_CHANGED_ONLY (Only files changed since last build, or latest patch set on initial run)
    $h = hash_file('sha256', $full);
    $currHashes[$rel] = $h;
    $isChanged = empty($prevHashes)
        ? in_array($rel, $initialPatchSeed, true)
        : (!isset($prevHashes[$rel]) || $prevHashes[$rel] !== $h);

    if ($isChanged) {
        $dst3 = $patchOnlyDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (!is_dir(dirname($dst3))) @mkdir(dirname($dst3), 0777, true);
        copy($full, $dst3);
        $patchCount++;
    }
}

file_put_contents($hashFile, json_encode($currHashes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");

$readmeText = <<<TXT
===========================================================================
LP-PAO Smart Data — คู่มือเลือกโฟลเดอร์สำหรับอัปโหลดขึ้น Production (ไม่ชน DB)
===========================================================================
เป้าหมายบน Server จริง (FileZilla SFTP: serrmt.lp-pao.go.th พอร์ต 2222):
  /home/service1/public_html/

1) 02_UI_ONLY_NO_DB/  ({$uiOnlyCount} ไฟล์) — ปลอดภัยสูงสุด 100% สำหรับงานแก้หน้าเว็บ!
   - มีเฉพาะไฟล์หน้าบ้าน (HTML, JS, CSS, รูปภาพ)
   - ไม่มีไฟล์ PHP หรือไฟล์เชื่อมต่อฐานข้อมูลแม้แต่ไฟล์เดียว
   - ใช้เมื่อปรับสี ข้อความ กราฟ ปุ่ม หรือ UI ทั่วไป

2) 01_SAFE_APP_UPDATE/  ({$safeAppCount} ไฟล์) — อัปเดตโค้ดครบทั้งหน้าบ้านและหลังบ้าน PHP
   - มีทั้ง UI + PHP (api.php, collectors.php, public_api.php ฯลฯ)
   - คัดแยก runtime/, cloud_snapshots/, .env, db_config.json, config.json,
     domain_config.json ออกหมดแล้ว — ลากทับ /home/service1/public_html/ ได้เสมอ
     โดยไม่กระทบการเชื่อมต่อ service1_db หรือบัญชี Admin บน Server จริง

3) 03_PATCH_CHANGED_ONLY/  ({$patchCount} ไฟล์) — เฉพาะไฟล์ที่เพิ่งแก้ไขในรอบล่าสุด
   - ระบบเทียบ SHA-256 กับรอบก่อนหน้าแล้วคัดเฉพาะไฟล์ที่เปลี่ยนมาวางไว้ให้
   - ลากเฉพาะโฟลเดอร์นี้ไปทับ /home/service1/public_html/ ได้ทันที ไม่ต้องหาเองทีละไฟล์

4) sql/ — ไฟล์โครงสร้างฐานข้อมูลปลอดภัย (รันเฉพาะรอบที่มีเพิ่มตาราง/คอลัมน์ใหม่)

* คำสั่งสร้างชุดโฟลเดอร์นี้ใหม่ทุกครั้งหลังแก้โค้ด:
  powershell -ExecutionPolicy Bypass -File d:\LP-PAO_Smart_Data\scripts\build_prod_release.ps1
* หรือกดดับเบิลคลิก deploy_to_prod.bat เพื่ออัปโหลดอัตโนมัติโดยไม่ต้องใช้ FileZilla
===========================================================================
TXT;
file_put_contents($deployBase . DIRECTORY_SEPARATOR . 'README_FOLDERS.txt', $readmeText . "\n");

echo "Built Separated Safe Folders:\n";
echo "  - 01_SAFE_APP_UPDATE    : {$safeAppCount} files (Full UI+PHP, ZERO DB credentials/runtime)\n";
echo "  - 02_UI_ONLY_NO_DB      : {$uiOnlyCount} files (Pure UI only, ZERO PHP/DB files)\n";
echo "  - 03_PATCH_CHANGED_ONLY : {$patchCount} files (Only files modified since last release)\n";

// Also refresh MariaDB 10.11 safe non-destructive SQL files
if (file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'build_safe_sql.php')) {
    include __DIR__ . DIRECTORY_SEPARATOR . 'build_safe_sql.php';
}
