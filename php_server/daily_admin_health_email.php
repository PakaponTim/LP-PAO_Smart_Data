<?php
// =========================================================================
// LP-PAO Smart Data — Daily 00:00 ICT Admin Production Health & Audit Email
// Scheduled via Linux Crontab at 00:00 Asia/Bangkok (17:00 UTC):
//   0 17 * * * /usr/bin/php /home/service1/public_html/php_server/daily_admin_health_email.php >> /home/service1/tmp/daily_health_email.log 2>&1
//
// CLI Flags:
//   --test     : Send an immediate preview email labeled [ทดสอบระบบ]
//   --dry-run  : Run full audit & print JSON summary without sending email
//   --to=email : Override target admin email address
// =========================================================================

$isCli = (PHP_SAPI === 'cli');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notifier.php';
require_once __DIR__ . '/system_log.php';
require_once __DIR__ . '/backup_manager.php';

if (!$isCli) {
    security_apply_http_headers(true);
    header('Content-Type: application/json; charset=utf-8');
    if (!security_verify_cron_or_admin(false)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Forbidden: Admin session or CRON_SECRET required'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

@set_time_limit(120);
$args = $isCli ? ($argv ?? []) : [];
$isTest   = in_array('--test', $args, true) || !empty($_GET['test']);
$isDryRun = in_array('--dry-run', $args, true) || !empty($_GET['dry_run']);
$toOverride = '';
foreach ($args as $a) {
    if (strpos($a, '--to=') === 0) {
        $toOverride = trim(substr($a, 5));
    }
}

function admin_probe_url(string $url, array $headers = [], int $timeout = 12): array {
    $t0 = microtime(true);
    $ch = curl_init($url);
    $baseHeaders = array_merge([
        'Accept: application/json, text/html, */*',
        'User-Agent: LP-PAO-AdminAudit/1.0',
    ], $headers);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => $baseHeaders,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $ms = (int)round((microtime(true) - $t0) * 1000);
    return [
        'url'    => $url,
        'code'   => $code,
        'ms'     => $ms,
        'bytes'  => is_string($body) ? strlen($body) : 0,
        'ok'     => ($code >= 200 && $code < 300),
        'error'  => $err,
        'body'   => is_string($body) ? $body : '',
    ];
}

function resolve_admin_health_emails(string $override = ''): array {
    $emails = [];
    if ($override !== '' && filter_var($override, FILTER_VALIDATE_EMAIL)) {
        return [$override];
    }
    $envEmails = trim((string)env_val('ADMIN_HEALTH_EMAIL', ''));
    if ($envEmails !== '') {
        foreach (explode(',', $envEmails) as $e) {
            $e = trim($e);
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $emails[] = $e;
        }
    }
    if (empty($emails) && function_exists('get_accounts_data')) {
        $acc = get_accounts_data();
        foreach (($acc['users'] ?? []) as $u) {
            if (($u['role'] ?? '') === 'admin' && !empty($u['username']) && filter_var($u['username'], FILTER_VALIDATE_EMAIL)) {
                $emails[] = trim((string)$u['username']);
            }
        }
    }
    if (empty($emails)) {
        $cfg = get_app_config();
        $smtpUser = trim((string)($cfg['notifications']['smtp']['user'] ?? ''));
        if ($smtpUser !== '' && filter_var($smtpUser, FILTER_VALIDATE_EMAIL)) {
            $emails[] = $smtpUser;
        }
    }
    return array_values(array_unique($emails));
}

function h_esc(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

// -------------------------------------------------------------------------
// 1. Time Window & Basic Context
// -------------------------------------------------------------------------
$nowTs = time();
$nowStr = date('Y-m-d H:i:s', $nowTs);
$windowEnd = $nowStr;
$windowStart = date('Y-m-d H:i:s', $nowTs - 86400);
$reportDateThai = format_thai_date($isTest ? $nowTs : ($nowTs - 3600));
$dCfg = get_domain_config();
$baseUrl = rtrim((string)($dCfg['primary_domain'] ?? ''), '/');
if ($baseUrl === '' || strpos($baseUrl, 'your-domain.com') !== false) {
    $baseUrl = 'https://service.lp-pao.go.th/service1';
}

$issues = [];
$warnings = [];

// -------------------------------------------------------------------------
// 2. Database Destination Audit (service1_db)
// -------------------------------------------------------------------------
$dbConnected = false;
$dbLatencyMs = 0;
$dbName = env_val('DB_NAME', 'service1_db');
$dbError = null;
$tableStats = [];
$moduleStats = [];
$recentErrors = [];
$totalCycles24h = 0;
$fullCycles24h = 0;
$partialCycles24h = 0;
$failedCycles24h = 0;
$futureRowTotal = 0;
$remainingTsCols = 0;
$totalDbRows = 0;

$monitoredTables = [
    ['name' => 'tbl_water_disaster_monitoring', 'label' => 'ระดับน้ำ (Water)',           'ts' => 'recorded_at'],
    ['name' => 'tbl_rainfall_monitoring',       'label' => 'ปริมาณฝน (Rainfall)',        'ts' => 'recorded_at'],
    ['name' => 'tbl_drought_monitoring',        'label' => 'อ่างเก็บน้ำ (Drought)',      'ts' => 'recorded_at'],
    ['name' => 'tbl_pm25_monitoring',           'label' => 'ฝุ่น PM2.5',                 'ts' => 'recorded_at'],
    ['name' => 'tbl_complaints_monitoring',     'label' => 'เรื่องร้องเรียน Traffy',     'ts' => 'recorded_at'],
    ['name' => 'tbl_traffy_geo_archive',        'label' => 'คลังพิกัด GPS Traffy',       'ts' => 'synced_at'],
    ['name' => 'tbl_alert_notifications',       'label' => 'ประวัติแจ้งเตือนภัย',        'ts' => 'created_at'],
    ['name' => 'tbl_system_logs',               'label' => 'บันทึกการทำงานระบบ (Logs)',  'ts' => 'started_at'],
    ['name' => 'app_ingest_batches',            'label' => 'ชุดข้อมูลนำเข้า (Batches)',   'ts' => 'committed_at'],
];

try {
    $tDb = microtime(true);
    $pdo = get_db();
    $pdo->query('SELECT 1');
    $dbLatencyMs = (int)round((microtime(true) - $tDb) * 1000);
    $dbConnected = true;

    $allDbTables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $remainingTsCols = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'timestamp'")->fetchColumn();

    foreach ($monitoredTables as $mt) {
        $t = $mt['name'];
        $tsCol = $mt['ts'];
        $exists = in_array($t, $allDbTables, true);
        if (!$exists) {
            $issues[] = "ไม่พบตาราง {$t} ในฐานข้อมูล {$dbName}";
            $tableStats[] = ['name' => $t, 'label' => $mt['label'], 'exists' => false, 'total' => 0, 'added24h' => 0, 'latest' => '-', 'future' => 0];
            continue;
        }
        $total = (int)$pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
        $totalDbRows += $total;
        $st24 = $pdo->prepare("SELECT COUNT(*) FROM `{$t}` WHERE `{$tsCol}` >= ?");
        $st24->execute([$windowStart]);
        $added24h = (int)$st24->fetchColumn();
        $latest = (string)($pdo->query("SELECT MAX(`{$tsCol}`) FROM `{$t}`")->fetchColumn() ?: '-');
        $fut = (int)$pdo->query("SELECT COUNT(*) FROM `{$t}` WHERE `{$tsCol}` > DATE_ADD(NOW(), INTERVAL 5 MINUTE)")->fetchColumn();
        $futureRowTotal += $fut;
        if ($fut > 0) {
            $issues[] = "พบข้อมูลเวลาล้ำหน้าอนาคต {$fut} แถวในตาราง {$t}";
        }
        if (in_array($t, ['tbl_water_disaster_monitoring', 'tbl_rainfall_monitoring', 'tbl_drought_monitoring', 'tbl_pm25_monitoring'], true)) {
            $ageMin = ($latest !== '-' && strtotime($latest)) ? (int)round(($nowTs - strtotime($latest)) / 60) : 9999;
            if ($ageMin > 90) {
                $issues[] = "{$mt['label']} ไม่มีข้อมูลใหม่มาแล้ว {$ageMin} นาที (ล่าสุด {$latest})";
            }
        }
        $tableStats[] = [
            'name'     => $t,
            'label'    => $mt['label'],
            'exists'   => true,
            'total'    => $total,
            'added24h' => $added24h,
            'latest'   => $latest,
            'future'   => $fut,
        ];
    }

    // Collector 24h performance from tbl_system_logs
    $modOrder = [
        'water'        => 'ระดับน้ำ (ThaiWater)',
        'rainfall'     => 'ปริมาณฝน 24 ชม. (ThaiWater)',
        'drought'      => 'อ่างเก็บน้ำ 36 แห่ง (ThaiWater)',
        'pm25'         => 'ฝุ่น PM2.5 (ThaiWater/Air4Thai)',
        'complaints'   => 'เรื่องร้องเรียน (Traffy Fondue)',
        'notification' => 'ระบบส่งแจ้งเตือน Email/LINE',
        'backup'       => 'ระบบสำรองฐานข้อมูลอัตโนมัติ',
    ];
    $stMod = $pdo->prepare(
        "SELECT module,
                COUNT(*) AS runs,
                SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS ok_cnt,
                SUM(CASE WHEN status IN ('partial','warning') THEN 1 ELSE 0 END) AS warn_cnt,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS fail_cnt,
                SUM(row_count) AS rows_sum,
                ROUND(AVG(duration_ms)) AS avg_ms,
                MAX(started_at) AS last_at
         FROM tbl_system_logs
         WHERE started_at >= ?
         GROUP BY module"
    );
    $stMod->execute([$windowStart]);
    $rawModMap = [];
    foreach ($stMod->fetchAll(PDO::FETCH_ASSOC) as $rm) {
        $rawModMap[$rm['module']] = $rm;
    }
    foreach ($modOrder as $mKey => $mLabel) {
        $rm = $rawModMap[$mKey] ?? null;
        $runs = (int)($rm['runs'] ?? 0);
        $okCnt = (int)($rm['ok_cnt'] ?? 0);
        $warnCnt = (int)($rm['warn_cnt'] ?? 0);
        $failCnt = (int)($rm['fail_cnt'] ?? 0);
        $pct = $runs > 0 ? round((($okCnt + $warnCnt) / $runs) * 100, 1) : 0;
        if ($failCnt > 0 && $mKey === 'complaints') {
            $warnings[] = "โมดูล Traffy Fondue ดึงข้อมูลไม่สำเร็จ {$failCnt} ครั้งใน 24 ชม. (ตรวจสอบ Traffy Token/Cookie ใน index.html แท็บเรื่องร้องเรียน)";
        } elseif ($failCnt > 0 && in_array($mKey, ['water', 'rainfall', 'drought', 'pm25'], true)) {
            if ($pct < 90) {
                $issues[] = "โมดูล {$mLabel} ล้มเหลว {$failCnt}/{$runs} รอบใน 24 ชม. (สำเร็จ {$pct}%)";
            } else {
                $warnings[] = "โมดูล {$mLabel} ขัดข้องชั่วคราว {$failCnt}/{$runs} รอบใน 24 ชม. (สำเร็จ {$pct}%)";
            }
        }
        $moduleStats[] = [
            'module'  => $mKey,
            'label'   => $mLabel,
            'runs'    => $runs,
            'ok'      => $okCnt,
            'warn'    => $warnCnt,
            'fail'    => $failCnt,
            'pct'     => $pct,
            'rows'    => (int)($rm['rows_sum'] ?? 0),
            'avgMs'   => (int)($rm['avg_ms'] ?? 0),
            'lastAt'  => (string)($rm['last_at'] ?? '-'),
        ];
    }

    // Cycle summary (system module runs)
    $stCyc = $pdo->prepare(
        "SELECT status, COUNT(*) AS cnt FROM tbl_system_logs
         WHERE module = 'system' AND action LIKE '%ดึงข้อมูล%' AND started_at >= ?
         GROUP BY status"
    );
    $stCyc->execute([$windowStart]);
    foreach ($stCyc->fetchAll(PDO::FETCH_ASSOC) as $cr) {
        $c = (int)$cr['cnt'];
        $totalCycles24h += $c;
        if ($cr['status'] === 'success') $fullCycles24h += $c;
        elseif (in_array($cr['status'], ['partial', 'warning'], true)) $partialCycles24h += $c;
        elseif ($cr['status'] === 'failed') $failedCycles24h += $c;
    }

    // Latest distinct error messages (last 24h)
    $stErr = $pdo->prepare(
        "SELECT module, started_at, summary, error_detail
         FROM tbl_system_logs
         WHERE status = 'failed' AND started_at >= ?
         ORDER BY id DESC LIMIT 6"
    );
    $stErr->execute([$windowStart]);
    $recentErrors = $stErr->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $dbConnected = false;
    $dbError = $e->getMessage();
    $issues[] = "เชื่อมต่อฐานข้อมูล {$dbName} ไม่สำเร็จ: {$dbError}";
}

// -------------------------------------------------------------------------
// 3. Upstream Source Live Probes (ต้นทางทั้ง 5 แหล่ง)
// -------------------------------------------------------------------------
$appCfg = get_app_config();
$traffyHeaders = ['Origin: https://citydata.traffy.in.th', 'Referer: https://citydata.traffy.in.th/'];
if (!empty($appCfg['traffyAuth']['cookie'])) {
    $traffyHeaders[] = 'Cookie: ' . $appCfg['traffyAuth']['cookie'];
}
if (!empty($appCfg['traffyAuth']['token'])) {
    $traffyHeaders[] = 'Authorization: Bearer ' . $appCfg['traffyAuth']['token'];
}
$traffyOrgId = !empty($appCfg['traffyAuth']['orgId']) ? $appCfg['traffyAuth']['orgId'] : '19022';

$upstreamDefs = [
    ['name' => 'ThaiWater30 — ระดับน้ำ (Water)',    'url' => 'https://api-v3.thaiwater.net/api/v1/thaiwater30/provinces/waterlevel?province_code=52', 'headers' => ['Origin: https://lampang.thaiwater.net']],
    ['name' => 'ThaiWater30 — ปริมาณฝน 24 ชม.',      'url' => 'https://api-v3.thaiwater.net/api/v1/thaiwater30/provinces/rain24?province_code=52',     'headers' => ['Origin: https://lampang.thaiwater.net']],
    ['name' => 'ThaiWater30 — อ่างเก็บน้ำ (Dam)',   'url' => 'https://api-v3.thaiwater.net/api/v1/thaiwater30/provinces/dam?province_code=52',        'headers' => ['Origin: https://lampang.thaiwater.net']],
    ['name' => 'ThaiWater30 — PM2.5 / Weather',     'url' => 'https://api-v3.thaiwater.net/api/v1/thaiwater30/public/thaiwater/weather',                'headers' => ['Origin: https://lampang.thaiwater.net']],
    ['name' => 'Traffy Fondue Private API',          'url' => 'https://api.traffy.in.th/postgrest/view_private_post_info?limit=1&org_id=eq.' . rawurlencode($traffyOrgId), 'headers' => $traffyHeaders],
];
$upstreamProbes = [];
foreach ($upstreamDefs as $ud) {
    $p = admin_probe_url($ud['url'], $ud['headers'], 15);
    $note = $p['ok'] ? 'เชื่อมต่อปกติ' : ($p['code'] === 401 ? 'HTTP 401 (Traffy Cookie หมดอายุ)' : ("HTTP {$p['code']} " . ($p['error'] ?: 'ไม่ตอบสนอง')));
    if (!$p['ok']) {
        if ($p['code'] === 401 && stripos($ud['name'], 'Traffy') !== false) {
            $warnings[] = 'ต้นทาง Traffy Fondue ตอบ HTTP 401 — กรุณาอัปเดต Token/Cookie ใหม่ในหน้า index.html แท็บเรื่องร้องเรียน';
        } else {
            $issues[] = "ต้นทาง {$ud['name']} ขัดข้อง ({$note})";
        }
    }
    $upstreamProbes[] = [
        'name' => $ud['name'],
        'ok'   => $p['ok'],
        'code' => $p['code'],
        'ms'   => $p['ms'],
        'note' => $note,
    ];
}

// -------------------------------------------------------------------------
// 4. Destination Live Web & Security Probes (ปลายทาง Production)
// -------------------------------------------------------------------------
$destDefs = [
    ['name' => 'หน้าแรกประชาชน (/service1/)',              'url' => "{$baseUrl}/",                                                   'expectBlocked' => false],
    ['name' => 'API Health (/api/health)',                  'url' => "{$baseUrl}/endpoint.php?r=/api/health",                         'expectBlocked' => false],
    ['name' => 'API Overview (/api/public/overview)',       'url' => "{$baseUrl}/endpoint.php?r=/api/public/overview",                'expectBlocked' => false],
    ['name' => 'API Environment (/api/public/environment)', 'url' => "{$baseUrl}/endpoint.php?r=/api/public/environment",             'expectBlocked' => false],
    ['name' => 'API Traffy (/api/public/traffy)',           'url' => "{$baseUrl}/endpoint.php?r=" . rawurlencode('/api/public/traffy?period=all'), 'expectBlocked' => false],
    ['name' => 'ล็อกความปลอดภัย db_config.json',           'url' => "{$baseUrl}/runtime/php_7000/db_config.json",                    'expectBlocked' => true],
    ['name' => 'ล็อกความปลอดภัย accounts.json',            'url' => "{$baseUrl}/runtime/security/accounts.json",                     'expectBlocked' => true],
];
$destProbes = [];
foreach ($destDefs as $dd) {
    $p = admin_probe_url($dd['url'], [], 12);
    if ($dd['expectBlocked']) {
        $leakedJson = ($p['code'] === 200 && (
            strpos($p['body'], 'DB_PASS') !== false ||
            strpos($p['body'], 'password_hash') !== false ||
            strpos($p['body'], '"users"') !== false ||
            strpos($p['body'], 'CRON_SECRET') !== false
        ));
        $ok = !$leakedJson;
        $note = $ok ? "ป้องกันปลอดภัย (HTTP {$p['code']} · ไม่พบข้อมูลลับ)" : '⚠️ ไฟล์ลับเข้าถึงได้จากภายนอก!';
        if (!$ok) $issues[] = "ช่องโหว่ความปลอดภัย: {$dd['name']} เปิดเผยข้อมูลลับ";
    } else {
        $ok = $p['ok'];
        $note = $ok ? "ปกติ (" . round($p['bytes'] / 1024, 1) . " KB)" : ("HTTP {$p['code']} " . ($p['error'] ?: 'ผิดพลาด'));
        if (!$ok) $issues[] = "ปลายทาง {$dd['name']} ตอบกลับ HTTP {$p['code']}";
    }
    $destProbes[] = [
        'name' => $dd['name'],
        'ok'   => $ok,
        'code' => $p['code'],
        'ms'   => $p['ms'],
        'note' => $note,
    ];
}

// -------------------------------------------------------------------------
// 5. Server Storage, Backups, Queues & GitHub Cloud Status
// -------------------------------------------------------------------------
$diskFreeGb = round((@disk_free_space(LP_PAO_ROOT) ?: 0) / 1073741824, 2);
$diskTotalGb = round((@disk_total_space(LP_PAO_ROOT) ?: 1) / 1073741824, 2);
$diskFreePct = $diskTotalGb > 0 ? round(($diskFreeGb / $diskTotalGb) * 100, 1) : 0;
if ($diskFreeGb < 2.0) $issues[] = "พื้นที่ดิสก์บน Server เหลือน้อยมาก ({$diskFreeGb} GB)";

$retryCount = function_exists('retry_queue_count') ? retry_queue_count() : 0;
$spoolCount = function_exists('db_spool_count') ? db_spool_count() : 0;
$backups = function_exists('backup_list_files') ? backup_list_files() : [];
$latestBk = !empty($backups) ? $backups[0] : null;
$freshnessLatest = read_json_file(LP_PAO_RUNTIME_DIR . DIRECTORY_SEPARATOR . 'freshness_latest.json', []);

// Check GitHub Actions latest cloud snapshot run
$ghProbe = admin_probe_url('https://raw.githubusercontent.com/PakaponTim/LP-PAO_Smart_Data/main/cloud_snapshots/collector_runs_3d.json?ts=' . $nowTs, [], 10);
$ghLatestRun = '-';
$ghRuns3d = 0;
if ($ghProbe['ok']) {
    $ghJson = json_decode($ghProbe['body'], true);
    if (is_array($ghJson)) {
        $ghLatestRun = (string)($ghJson['updated_at_ict'] ?? '-');
        $ghRuns3d = (int)($ghJson['total_runs_3d'] ?? 0);
    }
}

// -------------------------------------------------------------------------
// 6. Overall Grade & Email HTML Builder
// -------------------------------------------------------------------------
$hasCritical = !empty($issues);
$hasWarning  = !$hasCritical && !empty($warnings);
$overallStatus = $hasCritical ? 'CRITICAL' : ($hasWarning ? 'WARNING' : 'HEALTHY');
$overallLabel  = $hasCritical ? '🚨 พบจุดต้องตรวจสอบเร่งด่วน' : ($hasWarning ? '⚠️ ระบบหลักทำงานปกติ (มีข้อควรติดตาม)' : '✅ ระบบทำงานสมบูรณ์ 100%');
$bannerBg      = $hasCritical ? '#991b1b' : ($hasWarning ? '#b45309' : '#065f46');
$bannerSubBg   = $hasCritical ? '#fef2f2' : ($hasWarning ? '#fffbeb' : '#ecfdf5');
$bannerBorder  = $hasCritical ? '#fca5a5' : ($hasWarning ? '#fcd34d' : '#6ee7b7');

$coreOkRuns = 0;
$coreTotalRuns = 0;
foreach ($moduleStats as $ms) {
    if (in_array($ms['module'], ['water', 'rainfall', 'drought', 'pm25'], true)) {
        $coreOkRuns += ($ms['ok'] + $ms['warn']);
        $coreTotalRuns += $ms['runs'];
    }
}
$coreSuccessPct = $coreTotalRuns > 0 ? round(($coreOkRuns / $coreTotalRuns) * 100, 1) : 100;

$subjectPrefix = $isTest ? '[ทดสอบระบบ] ' : '';
$subject = "{$subjectPrefix}[LP-PAO Smart Data] รายงานสุขภาพระบบ Production ประจำวันที่ {$reportDateThai} — "
    . ($hasCritical ? 'พบปัญหาต้องแก้ไข' : ($hasWarning ? "ปกติ ({$coreSuccessPct}% · มีจุดติดตาม)" : "ปกติ 100%"));

$issuesHtml = '';
if (!empty($issues) || !empty($warnings)) {
    $items = '';
    foreach ($issues as $iss) {
        $items .= '<li style="margin:4px 0;color:#991b1b;"><strong>[เร่งด่วน]</strong> ' . h_esc($iss) . '</li>';
    }
    foreach ($warnings as $wrn) {
        $items .= '<li style="margin:4px 0;color:#92400e;"><strong>[ติดตาม]</strong> ' . h_esc($wrn) . '</li>';
    }
    $issuesHtml = '
      <div style="margin:16px 0;padding:14px 16px;background:' . $bannerSubBg . ';border:1px solid ' . $bannerBorder . ';border-radius:10px;">
        <div style="font-weight:700;font-size:14px;color:#0f172a;margin-bottom:6px;">📌 สิ่งที่ Admin ควรตรวจสอบ</div>
        <ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.55;">' . $items . '</ul>
      </div>';
}

$upstreamRowsHtml = '';
foreach ($upstreamProbes as $up) {
    $badge = $up['ok']
        ? '<span style="background:#dcfce7;color:#166534;padding:2px 8px;border-radius:999px;font-weight:700;font-size:11px;">ปกติ</span>'
        : '<span style="background:#fee2e2;color:#991b1b;padding:2px 8px;border-radius:999px;font-weight:700;font-size:11px;">ขัดข้อง</span>';
    $upstreamRowsHtml .= '<tr>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;">' . h_esc($up['name']) . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:center;">' . $badge . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:center;">HTTP ' . (int)$up['code'] . ' (' . (int)$up['ms'] . ' ms)</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;color:#475569;">' . h_esc($up['note']) . '</td>'
        . '</tr>';
}

$modRowsHtml = '';
foreach ($moduleStats as $ms) {
    $pctColor = ($ms['runs'] === 0) ? '#64748b' : ($ms['pct'] >= 95 ? '#166534' : ($ms['pct'] >= 70 ? '#b45309' : '#991b1b'));
    $modRowsHtml .= '<tr>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;">' . h_esc($ms['label']) . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:center;">' . $ms['runs'] . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:center;color:#166534;font-weight:600;">' . ($ms['ok'] + $ms['warn']) . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:center;color:' . ($ms['fail'] > 0 ? '#991b1b' : '#64748b') . ';font-weight:600;">' . $ms['fail'] . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:center;font-weight:700;color:' . $pctColor . ';">' . ($ms['runs'] > 0 ? ($ms['pct'] . '%') : '-') . '</td>'
        . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;text-align:right;">' . number_format($ms['rows']) . '</td>'
        . '</tr>';
}

$tblRowsHtml = '';
foreach ($tableStats as $ts) {
    $tblRowsHtml .= '<tr>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;">' . h_esc($ts['label']) . '<br/><span style="font-size:11px;color:#64748b;font-family:monospace;">' . h_esc($ts['name']) . '</span></td>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right;font-weight:600;">' . number_format($ts['total']) . '</td>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right;color:#0f766e;font-weight:700;">+' . number_format($ts['added24h']) . '</td>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:center;font-size:12px;">' . h_esc($ts['latest']) . '</td>'
        . '</tr>';
}

$destRowsHtml = '';
foreach ($destProbes as $dp) {
    $badge = $dp['ok']
        ? '<span style="background:#dcfce7;color:#166534;padding:2px 8px;border-radius:999px;font-weight:700;font-size:11px;">ผ่าน</span>'
        : '<span style="background:#fee2e2;color:#991b1b;padding:2px 8px;border-radius:999px;font-weight:700;font-size:11px;">ผิดพลาด</span>';
    $destRowsHtml .= '<tr>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;">' . h_esc($dp['name']) . '</td>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:center;">' . $badge . '</td>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:center;">' . (int)$dp['ms'] . ' ms</td>'
        . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;color:#475569;">' . h_esc($dp['note']) . '</td>'
        . '</tr>';
}

$errLogHtml = '';
if (!empty($recentErrors)) {
    $errItems = '';
    foreach ($recentErrors as $er) {
        $det = mb_substr(trim((string)($er['error_detail'] ?? '')), 0, 140);
        $errItems .= '<li style="margin:4px 0;"><code>' . h_esc((string)$er['started_at']) . '</code> <strong>[' . h_esc((string)$er['module']) . ']</strong> ' . h_esc((string)$er['summary']) . ($det !== '' ? ' — <span style="color:#64748b;">' . h_esc($det) . '</span>' : '') . '</li>';
    }
    $errLogHtml = '<div style="margin-top:14px;padding:12px 14px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;font-size:12px;">'
        . '<div style="font-weight:700;color:#334155;margin-bottom:4px;">📋 รายการ Error ล่าสุดใน 24 ชม. (สูงสุด 6 รายการ)</div>'
        . '<ul style="margin:0;padding-left:18px;line-height:1.5;">' . $errItems . '</ul></div>';
}

$bkSummary = $latestBk
    ? ($latestBk['filename'] . ' (' . round(((float)($latestBk['sizeKb'] ?? 0)) / 1024, 2) . ' MB · ' . ($latestBk['createdAt'] ?? '-') . ')')
    : 'ยังไม่มีไฟล์สำรอง';

$htmlBody = '<!DOCTYPE html><html lang="th"><head><meta charset="UTF-8"></head>'
    . '<body style="margin:0;padding:16px;background:#f1f5f9;font-family:\'Sarabun\',\'Segoe UI\',Tahoma,sans-serif;color:#0f172a;">'
    . '<div style="max-width:760px;margin:0 auto;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #cbd5e1;">'
    // Header Banner
    . '<div style="background:' . $bannerBg . ';color:#ffffff;padding:20px 24px;">'
    . '<div style="font-size:12px;opacity:0.9;letter-spacing:0.3px;">LP-PAO SMART DATA · DAILY PRODUCTION ADMIN AUDIT (00:00 น.)</div>'
    . '<div style="font-size:20px;font-weight:700;margin-top:4px;">' . h_esc($overallLabel) . '</div>'
    . '<div style="font-size:13px;opacity:0.95;margin-top:6px;">ประจำวันที่ ' . h_esc($reportDateThai) . ' · ตรวจเมื่อ ' . h_esc($nowStr) . ' น. · Server: <strong>' . h_esc($baseUrl) . '</strong></div>'
    . '</div>'
    // Body Container
    . '<div style="padding:20px 24px;">'
    // KPI Strip
    . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border-spacing:8px 0;margin:0 -8px 14px -8px;"><tr>'
    . '<td width="25%" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;text-align:center;"><div style="font-size:11px;color:#64748b;">ความสำเร็จ 4 ด้านหลัก</div><div style="font-size:20px;font-weight:700;color:#065f46;">' . $coreSuccessPct . '%</div></td>'
    . '<td width="25%" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;text-align:center;"><div style="font-size:11px;color:#64748b;">ฐานข้อมูล ' . h_esc($dbName) . '</div><div style="font-size:18px;font-weight:700;color:' . ($dbConnected ? '#065f46' : '#991b1b') . ';">' . ($dbConnected ? ('ปกติ (' . $dbLatencyMs . 'ms)') : 'ขาดการเชื่อมต่อ') . '</div></td>'
    . '<td width="25%" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;text-align:center;"><div style="font-size:11px;color:#64748b;">จำนวนข้อมูลรวม</div><div style="font-size:18px;font-weight:700;color:#0f172a;">' . number_format($totalDbRows) . '</div></td>'
    . '<td width="25%" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;text-align:center;"><div style="font-size:11px;color:#64748b;">ดิสก์คงเหลือ</div><div style="font-size:18px;font-weight:700;color:#0369a1;">' . $diskFreeGb . ' GB</div></td>'
    . '</tr></table>'
    . $issuesHtml
    // Section 1: Upstream
    . '<h3 style="margin:18px 0 8px 0;font-size:15px;color:#065f46;border-left:4px solid #059669;padding-left:8px;">1. ตรวจสอบต้นทาง (Upstream APIs สด ณ เวลารายงาน)</h3>'
    . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;border:1px solid #e2e8f0;">'
    . '<thead><tr style="background:#0f172a;color:#ffffff;"><th style="padding:7px 10px;text-align:left;">แหล่งข้อมูลต้นทาง</th><th style="padding:7px 10px;text-align:center;">สถานะ</th><th style="padding:7px 10px;text-align:center;">การตอบสนอง</th><th style="padding:7px 10px;text-align:left;">หมายเหตุ</th></tr></thead>'
    . '<tbody>' . $upstreamRowsHtml . '</tbody></table>'
    // Section 2: Collector 24h
    . '<h3 style="margin:20px 0 8px 0;font-size:15px;color:#065f46;border-left:4px solid #059669;padding-left:8px;">2. สรุปผลการดึงข้อมูลอัตโนมัติ (รอบ 24 ชม. ล่าสุด: ' . $totalCycles24h . ' รอบ)</h3>'
    . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;border:1px solid #e2e8f0;">'
    . '<thead><tr style="background:#0f172a;color:#ffffff;"><th style="padding:7px 10px;text-align:left;">โมดูล</th><th style="padding:7px 10px;text-align:center;">รอบทั้งหมด</th><th style="padding:7px 10px;text-align:center;">สำเร็จ</th><th style="padding:7px 10px;text-align:center;">ล้มเหลว</th><th style="padding:7px 10px;text-align:center;">% สำเร็จ</th><th style="padding:7px 10px;text-align:right;">แถวที่บันทึก</th></tr></thead>'
    . '<tbody>' . $modRowsHtml . '</tbody></table>'
    . $errLogHtml
    // Section 3: Destination DB
    . '<h3 style="margin:20px 0 8px 0;font-size:15px;color:#065f46;border-left:4px solid #059669;padding-left:8px;">3. ตรวจสอบปลายทาง — ฐานข้อมูล ' . h_esc($dbName) . ' (เวลาไทยครบ 100%)</h3>'
    . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;border:1px solid #e2e8f0;">'
    . '<thead><tr style="background:#0f172a;color:#ffffff;"><th style="padding:7px 10px;text-align:left;">ตารางข้อมูล</th><th style="padding:7px 10px;text-align:right;">แถวทั้งหมด</th><th style="padding:7px 10px;text-align:right;">เพิ่มใหม่ (24 ชม.)</th><th style="padding:7px 10px;text-align:center;">ข้อมูลล่าสุด</th></tr></thead>'
    . '<tbody>' . $tblRowsHtml . '</tbody></table>'
    . '<div style="font-size:12px;color:#475569;margin-top:6px;">ตรวจความถูกต้องเวลา: ข้อมูลล้ำหน้าอนาคต <strong>' . $futureRowTotal . '</strong> แถว | คอลัมน์ TIMESTAMP คงเหลือ <strong>' . $remainingTsCols . '</strong> (ใช้ DATETIME เวลาไทยทั้งหมด)</div>'
    // Section 4: Live Web & Security
    . '<h3 style="margin:20px 0 8px 0;font-size:15px;color:#065f46;border-left:4px solid #059669;padding-left:8px;">4. ตรวจสอบปลายทาง — หน้าเว็บจริง, API สาธารณะ และความปลอดภัย</h3>'
    . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;border:1px solid #e2e8f0;">'
    . '<thead><tr style="background:#0f172a;color:#ffffff;"><th style="padding:7px 10px;text-align:left;">รายการตรวจสอบ</th><th style="padding:7px 10px;text-align:center;">ผลตรวจ</th><th style="padding:7px 10px;text-align:center;">เวลาตอบกลับ</th><th style="padding:7px 10px;text-align:left;">รายละเอียด</th></tr></thead>'
    . '<tbody>' . $destRowsHtml . '</tbody></table>'
    // Section 5: Infra, Backup, GitHub
    . '<h3 style="margin:20px 0 8px 0;font-size:15px;color:#065f46;border-left:4px solid #059669;padding-left:8px;">5. ทรัพยากร Server, ระบบสำรองข้อมูล และ GitHub Cloud</h3>'
    . '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;font-size:13px;line-height:1.7;">'
    . '• <strong>พื้นที่ดิสก์คงเหลือ:</strong> ' . $diskFreeGb . ' GB / ' . $diskTotalGb . ' GB (' . $diskFreePct . '%)<br/>'
    . '• <strong>คิวรอซ่อมอัตโนมัติ:</strong> Auto-Retry = ' . $retryCount . ' | DB Spool = ' . $spoolCount . '<br/>'
    . '• <strong>ไฟล์สำรองฐานข้อมูลเข้ารหัส (AES-256):</strong> มี ' . count($backups) . ' ไฟล์ | ล่าสุด: ' . h_esc($bkSummary) . '<br/>'
    . '• <strong>GitHub Cloud Snapshot ล่าสุด:</strong> ' . h_esc($ghLatestRun) . ' (รวม ' . $ghRuns3d . ' รอบใน 3 วัน)<br/>'
    . '• <strong>ลิงก์จัดการสำหรับ Admin:</strong> <a href="' . h_esc($baseUrl) . '/login.html" style="color:#0369a1;">เข้าสู่ระบบ Admin</a> | <a href="' . h_esc($baseUrl) . '/" style="color:#0369a1;">หน้าประชาชน</a> | <a href="' . h_esc($baseUrl) . '/endpoint.php?r=/api/health" style="color:#0369a1;">ดู Health JSON</a>'
    . '</div>'
    . '</div>'
    // Footer
    . '<div style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:12px 24px;font-size:11.5px;color:#64748b;text-align:center;">'
    . 'ส่งอัตโนมัติทุกวันเวลา 00:00 น. (Asia/Bangkok) จากระบบ LP-PAO Smart Data Production Server (serrmt.lp-pao.go.th)'
    . '</div></div></body></html>';

$recipients = resolve_admin_health_emails($toOverride);
$smtpCfg = $appCfg['notifications']['smtp'] ?? [];

$result = [
    'timestamp'      => $nowStr,
    'overallStatus'  => $overallStatus,
    'coreSuccessPct' => $coreSuccessPct,
    'issuesCount'    => count($issues),
    'warningsCount'  => count($warnings),
    'recipients'     => $recipients,
    'dryRun'         => $isDryRun,
    'emailSent'      => false,
    'error'          => null,
];

if ($isDryRun) {
    $result['subject'] = $subject;
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

if (empty($recipients)) {
    $result['error'] = 'ไม่พบอีเมล Admin ปลายทาง';
} elseif (empty($smtpCfg['user']) || empty($smtpCfg['pass'])) {
    $result['error'] = 'ยังไม่ได้ตั้งค่า Gmail SMTP user/pass ใน notification_secrets.json';
} else {
    $sendRes = php_smtp_send_email($smtpCfg, $recipients, $subject, $htmlBody);
    $result['emailSent'] = !empty($sendRes['success']);
    $result['error']     = $sendRes['error'] ?? null;
}

if ($dbConnected) {
    try {
        sys_log_record([
            'module'         => 'notification',
            'action'         => $isTest ? 'Daily Admin Health Email (Test)' : 'Daily Admin Health Email (00:00)',
            'status'         => $result['emailSent'] ? 'success' : 'failed',
            'trigger_source' => $isCli ? 'web_cron' : 'manual',
            'scheduled_slot' => date('H:i', $nowTs),
            'started_at'     => $nowStr,
            'finished_at'    => date('Y-m-d H:i:s'),
            'row_count'      => count($recipients),
            'summary'        => $result['emailSent']
                ? ("ส่งอีเมลสรุปสุขภาพระบบ Production ประจำวัน ({$overallStatus}) → " . implode(', ', $recipients))
                : ('ส่งอีเมลสรุปสุขภาพระบบประจำวันไม่สำเร็จ: ' . ($result['error'] ?? 'Unknown')),
            'error_detail'   => $result['error'],
        ]);
    } catch (Throwable $e) {}
}

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit($result['emailSent'] ? 0 : 1);
