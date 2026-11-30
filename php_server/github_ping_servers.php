<?php
// =========================================================================
// Water_System2 — Multi-Domain Cron Ping & Failover Probe for GitHub Actions
// Reads domain_config.json + optional GitHub Secrets (WATER_SERVER_CRON_URL,
// WATER_SERVER_BACKUP_CRON_URL), pings active Primary & Backup domains,
// and emits GitHub Actions outputs (`server_status`, `primary_url`, `backup_url`).
// =========================================================================

date_default_timezone_set('Asia/Bangkok');

require_once __DIR__ . '/config.php';

$dCfg = get_domain_config();
$secretPrimary = trim((string)getenv('WATER_SERVER_CRON_URL'));
$secretBackup  = trim((string)getenv('WATER_SERVER_BACKUP_CRON_URL'));

$primaryCron = $secretPrimary !== ''
    ? $secretPrimary
    : (!empty($dCfg['resolved']['primary']['active']) ? $dCfg['resolved']['primary']['cron'] : '');

$backupCron = '';
if ($secretBackup !== '') {
    $backupCron = $secretBackup;
} elseif (!empty($dCfg['failover_auto_ping_backup']) && !empty($dCfg['resolved']['backup']['active'])) {
    $backupCron = $dCfg['resolved']['backup']['cron'];
}

$targets = [];
if ($primaryCron !== '') $targets['primary'] = $primaryCron;
if ($backupCron !== '' && $backupCron !== $primaryCron) $targets['backup'] = $backupCron;

if (empty($targets)) {
    echo "[Ping-Servers] No live Primary or Backup domain configured (skipping server ping).\n";
    $statusOut = 'skipped';
    $results = [];
} else {
    $cronSecret = trim((string)(getenv('WATER_CRON_SECRET') ?: env_val('CRON_SECRET', '')));
    $healthByRole = [
        'primary' => !empty($dCfg['resolved']['primary']['active']) ? ($dCfg['resolved']['primary']['health'] ?? '') : '',
        'backup'  => !empty($dCfg['resolved']['backup']['active'])  ? ($dCfg['resolved']['backup']['health'] ?? '')  : '',
    ];
    $results = [];
    foreach ($targets as $role => $url) {
        $t0 = microtime(true);
        $httpCode = 0;
        $err = '';
        $probeUrl = $url;
        $usedHealthFallback = false;

        // If Production locks cron.php with CRON_SECRET and GitHub has no WATER_CRON_SECRET set,
        // probe the public /api/health endpoint directly (Production's own Linux crontab handles 30-min collection).
        if ($cronSecret === '' && !empty($healthByRole[$role])) {
            $probeUrl = $healthByRole[$role];
            $usedHealthFallback = true;
        }

        $signedHeaders = ($cronSecret !== '' && !$usedHealthFallback) ? security_sign_cron_headers($probeUrl, $cronSecret) : [];
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $reqHeaders = array_merge([
                'Accept: application/json, text/plain, */*',
                'User-Agent: Mozilla/5.0 (compatible; LP-PAO-HealthProbe/2.0; +https://service.lp-pao.go.th/service1)',
            ], $signedHeaders);
            $ch = curl_init($probeUrl);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 22,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTPHEADER     => $reqHeaders,
            ];
            curl_setopt_array($ch, $opts);
            $respBody = (string)@curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($httpCode >= 200 && $httpCode < 400) break;
            // Fallback to health endpoint if cron.php returned 403 (CRON_SECRET protected)
            if ($httpCode === 403 && !$usedHealthFallback && !empty($healthByRole[$role])) {
                $probeUrl = $healthByRole[$role];
                $signedHeaders = [];
                $usedHealthFallback = true;
            }
        }
        $durMs = (int)round((microtime(true) - $t0) * 1000);
        // Distinguish Cloudflare geo/WAF challenge from an actual server crash (5xx/connection failure)
        $isCfChallenge = ($httpCode === 403 && (stripos($respBody, 'cloudflare') !== false || stripos($respBody, 'cf-ray') !== false || stripos($respBody, 'Attention Required') !== false));
        $ok = ($httpCode >= 200 && $httpCode < 400);
        $results[$role] = ['url' => $probeUrl, 'ok' => $ok, 'cfBlocked' => $isCfChallenge, 'httpCode' => $httpCode, 'durationMs' => $durMs, 'error' => $err];
        $modeNote = $usedHealthFallback ? ' [health-probe]' : ' [cron-signed]';
        $statusText = $ok ? 'OK' : ($isCfChallenge ? 'CF_WAF_GEO_BLOCKED (Server Protected)' : "DOWN ({$err})");
        echo sprintf("[Ping-Servers] %-7s => %s | HTTP %d (%dms) %s%s\n", strtoupper($role), $probeUrl, $httpCode, $durMs, $statusText, $modeNote);
    }

    $pOk = isset($results['primary']) ? $results['primary']['ok'] : null;
    $pCf = isset($results['primary']) ? !empty($results['primary']['cfBlocked']) : false;
    $bOk = isset($results['backup']) ? $results['backup']['ok'] : null;

    if ($pOk === true && ($bOk === null || $bOk === true)) {
        $statusOut = 'ok';
    } elseif ($pCf && $bOk === null) {
        // Production is protected by Cloudflare Geo/WAF from US GitHub runner (not down — Production pulls snapshots directly!)
        $statusOut = 'protected_cf_waf';
    } elseif ($pOk === false && $bOk === true) {
        $statusOut = 'primary_down_backup_ok';
    } elseif ($pOk === true && $bOk === false) {
        $statusOut = 'backup_down';
    } else {
        $statusOut = 'all_down';
    }
}

$ghOutFile = getenv('GITHUB_OUTPUT');
if ($ghOutFile && is_writable(dirname($ghOutFile))) {
    $lines = [
        "server_status={$statusOut}",
        "primary_url=" . ($dCfg['resolved']['primary']['dashboard'] ?? ''),
        "backup_url=" . ($dCfg['resolved']['backup']['dashboard'] ?? ''),
    ];
    file_put_contents($ghOutFile, implode("\n", $lines) . "\n", FILE_APPEND);
}

echo "[Ping-Servers] Overall status: {$statusOut}\n";
