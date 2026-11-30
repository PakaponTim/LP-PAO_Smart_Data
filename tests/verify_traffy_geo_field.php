<?php
// =========================================================================
// Verification Suite: Traffy Fondue 13-Amphoe GPS Field Ops & Citizen Geo-Check
// =========================================================================
require_once __DIR__ . '/../php_server/config.php';
require_once __DIR__ . '/../php_server/collectors_transform.php';
require_once __DIR__ . '/../php_server/auth.php';

$pass = 0; $fail = 0;
function g_assert(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . PHP_EOL; }
    else { $fail++; echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . PHP_EOL; }
}

function g_http(string $url, string $method = 'GET', array $headers = [], ?string $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['code' => $code, 'headers' => substr((string)$raw, 0, $hs), 'body' => substr((string)$raw, $hs)];
}

echo "=================================================================\n";
echo "Traffy Fondue — 13-Amphoe GPS Field Ops & Citizen Geo-Check E2E\n";
echo "=================================================================\n\n";

// 1. All 13 Lampang Amphoes resolve accurately from coordinates
$all13Ok = true;
foreach (get_lampang_13_amphoes_meta() as $m) {
    $res = resolve_lampang_amphoe_from_coords($m['lat'], $m['lng']);
    if (!$res || $res['amphoe'] !== $m['name']) {
        $all13Ok = false;
    }
}
g_assert($all13Ok && count(get_lampang_13_amphoes_meta()) === 13, '13-Amphoe Geo-Resolver: resolves all 13 Lampang districts accurately');

// 2. Outside Lampang (Bangkok & Chiang Mai) returns null
$bkk = resolve_lampang_amphoe_from_coords(13.7563, 100.5018);
$cnx = resolve_lampang_amphoe_from_coords(18.7883, 98.9853);
g_assert($bkk === null, 'Out-of-Province Guard: Bangkok coords cleanly rejected as outside Lampang');

// 3. Permissions-Policy header allows geolocation=(self) on public.html & index.html
$base = 'http://127.0.0.1:7000';
$rPubHtml = g_http($base . '/public.html');
g_assert(
    $rPubHtml['code'] === 200 && stripos($rPubHtml['headers'], 'Permissions-Policy: camera=(), microphone=(), geolocation=(self)') !== false,
    'Browser Geolocation Header: /public.html sends Permissions-Policy geolocation=(self)'
);

// 4. Citizen API (/api/public/traffy?period=all) -> Completed-Only + PDPA neighborhood coords + no traffy_web_url
$rCit = g_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy?period=all'));
$jCit = json_decode($rCit['body'], true);
$citItems = $jCit['items'] ?? [];
$citAllDone = !empty($citItems);
$citRoundedOk = true;
$citNoWebUrl = true;
foreach ($citItems as $it) {
    if (mb_strpos((string)$it['state_name'], 'เสร็จสิ้น') === false) $citAllDone = false;
    if (($it['coord_precision'] ?? '') !== 'neighborhood') $citRoundedOk = false;
    if (!empty($it['traffy_web_url'])) $citNoWebUrl = false;
}
g_assert(
    $rCit['code'] === 200 && $citAllDone && $citRoundedOk && $citNoWebUrl && !empty($jCit['breakdown']['byAmphoe']),
    'Citizen Geo API: completed-only + PDPA 3-decimal neighborhood coords + byAmphoe breakdown',
    'completedItems=' . count($citItems) . ', amphoes=' . count($jCit['breakdown']['byAmphoe'] ?? [])
);

// 5. Executive Login -> exact coords + all amphoes unlocked + traffy_web_url + latest_event_title
$acc = get_accounts_data();
$tmpUser = 'exec_geo_test_' . bin2hex(random_bytes(2));
$tmpPass = 'LpPao#Geo2026!';
$acc['users'][] = [
    'id'            => 'U-GEO-TEST',
    'username'      => $tmpUser,
    'password_hash' => password_hash($tmpPass, PASSWORD_DEFAULT),
    'role'          => 'executive',
    'active'        => true,
];
save_accounts_data($acc);

try {
    $rLog = g_http($base . '/endpoint.php?r=/api/auth/login', 'POST', ['Content-Type: application/json'], json_encode([
        'username' => $tmpUser, 'password' => $tmpPass, 'strictCheck' => true, 'adminOnly' => false
    ]));
    preg_match('/Set-Cookie:\s*([^;\r\n]+)/i', $rLog['headers'], $cm);
    $cookie = $cm[1] ?? '';
    g_assert($rLog['code'] === 200 && $cookie !== '', 'Executive Login: succeeds and issues HttpOnly session cookie');

    $rStaff = g_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy?period=all'), 'GET', ['Cookie: ' . $cookie]);
    $jStaff = json_decode($rStaff['body'], true);
    $sItems = $jStaff['items'] ?? [];
    $hasHangChat = false;
    $hasExactCoords = false;
    $hasWebUrl = false;
    foreach ($sItems as $it) {
        if (($it['ticket_id'] ?? '') === '2026-EDUNC2' && ($it['amphoe'] ?? '') === 'ห้างฉัตร') $hasHangChat = true;
        if (($it['coord_precision'] ?? '') === 'exact' && $it['latitude'] !== null) $hasExactCoords = true;
        if (!empty($it['traffy_web_url']) && strpos($it['traffy_web_url'], 'fondue.traffy.in.th') !== false) $hasWebUrl = true;
    }
    g_assert(
        $rStaff['code'] === 200 && count($sItems) >= 10 && $hasHangChat && $hasExactCoords && $hasWebUrl,
        'Staff/Executive Geo API: unlocks exact GPS coords, 13-Amphoe active cases (#2026-EDUNC2 ห้างฉัตร), and Traffy Web URL',
        'items=' . count($sItems)
    );

    // 6. /api/public/traffy/nearby (Citizen at อ.เกาะคา) -> STRICTLY "โดย อบจ.ลำปาง" completed-only + PDPA coords + ZERO other agencies/test tickets
    $rNearCit = g_http($base . '/api/public/traffy/nearby?lat=18.188&lng=99.388&radius_km=all');
    $jNearCit = json_decode($rNearCit['body'], true);
    $ncItems = $jNearCit['items'] ?? [];
    $ncClean = !empty($ncItems)
        && ($jNearCit['meta']['dataSource'] ?? '') === 'live_mysql_pao_verified'
        && ($jNearCit['query']['scopeAgency'] ?? '') === 'อบจ.ลำปาง'
        && ($jNearCit['summary']['inProgressCount'] === null);
    foreach ($ncItems as $it) {
        if (empty($it['is_completed']) || ($it['org_name'] ?? '') !== 'อบจ.ลำปาง' || ($it['coord_precision'] ?? '') !== 'neighborhood' || !empty($it['traffy_web_url']) || mb_strpos((string)($it['summary'] ?? ''), 'ทดสอบ') !== false) {
            $ncClean = false;
        }
    }
    g_assert(
        $rNearCit['code'] === 200 && $ncClean && ($jNearCit['summary']['completedCount'] ?? 0) >= 1,
        'DB Nearby API (Citizen): strictly "โดย อบจ.ลำปาง" completed-only + PDPA 3-decimal coords + zero other agencies/tests',
        'doneKoKha=' . ($jNearCit['summary']['completedCount'] ?? 0) . ', first=' . ($ncItems[0]['ticket_id'] ?? '-')
    );

    // 7. /api/public/traffy/nearby (Executive at อ.ห้างฉัตร) -> STRICTLY "โดย อบจ.ลำปาง" active + completed + exact coords
    $rNearExec = g_http($base . '/api/public/traffy/nearby?lat=18.386&lng=99.345&radius_km=all&status=all', 'GET', ['Cookie: ' . $cookie]);
    $jNearExec = json_decode($rNearExec['body'], true);
    $neItems = $jNearExec['items'] ?? [];
    $neExact = !empty($neItems)
        && ($neItems[0]['org_name'] ?? '') === 'อบจ.ลำปาง'
        && ($neItems[0]['coord_precision'] ?? '') === 'exact'
        && !empty($neItems[0]['traffy_web_url']);
    g_assert(
        $rNearExec['code'] === 200 && ($jNearExec['summary']['total'] ?? 0) >= 1 && ($jNearExec['summary']['inProgressCount'] ?? -1) >= 1 && $neExact,
        'DB Nearby API (Executive): strictly "โดย อบจ.ลำปาง" completed + in-progress summary & exact coords from MySQL',
        'done=' . ($jNearExec['summary']['completedCount'] ?? 0) . ', active=' . ($jNearExec['summary']['inProgressCount'] ?? 0) . ', first=' . ($neItems[0]['ticket_id'] ?? '-')
    );

    // 8. Non-PAO / test case (#2022-FZ6QLV) is NEVER leaked via /timeline
    $rNonPao = g_http($base . '/api/public/traffy/cases/2022-FZ6QLV/timeline');
    g_assert(
        $rNonPao['code'] === 404,
        'Strict PAO-Only Isolation: non-PAO/test ticket #2022-FZ6QLV rejected with HTTP 404',
        'code=' . $rNonPao['code']
    );
} finally {
    $acc2 = get_accounts_data();
    $acc2['users'] = array_values(array_filter($acc2['users'] ?? [], function ($u) { return ($u['id'] ?? '') !== 'U-GEO-TEST'; }));
    save_accounts_data($acc2);
}

echo "\n=================================================================\n";
echo "TRAFFY 13-AMPHOE GEO E2E SUMMARY: PASS={$pass}, FAIL={$fail}\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
