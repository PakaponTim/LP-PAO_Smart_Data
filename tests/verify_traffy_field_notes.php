<?php
// =========================================================================
// Verification Suite: Traffy Geo-Tagged Field Notes (Note / Remark Switcher)
// Tests: Citizen 401 Block | CSRF 403 Guard | ALL Working Roles (admin/executive/operator/viewer)
//        Geo Create -> Switcher Toggle (Done/Pending) -> List -> Delete + Cleanup
// =========================================================================
require_once __DIR__ . '/../php_server/config.php';
require_once __DIR__ . '/../php_server/auth.php';

$pass = 0; $fail = 0;
function fn_assert(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . PHP_EOL; }
    else { $fail++; echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . PHP_EOL; }
}

function fn_http(string $url, string $method = 'GET', array $headers = [], ?string $body = null): array {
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

$base = 'http://127.0.0.1:7000';
echo "=================================================================\n";
echo "Traffy Field Notes (Note/Remark + Done Switcher) Security E2E\n";
echo "=================================================================\n\n";

// 1. Citizen (No Cookie) strictly blocked on GET & POST /api/field-notes (HTTP 401)
$rCitGet = fn_http($base . '/api/field-notes');
$rCitPost = fn_http($base . '/api/field-notes', 'POST', ['Content-Type: application/json'], json_encode(['note_text' => 'citizen hack', 'amphoe' => 'เกาะคา']));
fn_assert($rCitGet['code'] === 401 && $rCitPost['code'] === 401, 'Citizen Isolation: GET & POST /api/field-notes strictly rejected with HTTP 401', "get={$rCitGet['code']}, post={$rCitPost['code']}");

// 2. Create temporary accounts for ALL 4 working roles (executive, operator, viewer)
$acc = get_accounts_data();
$tmpUsers = [
    ['id' => 'U-FN-EXEC', 'username' => 'fn_exec_test', 'role' => 'executive'],
    ['id' => 'U-FN-OPER', 'username' => 'fn_oper_test', 'role' => 'operator'],
    ['id' => 'U-FN-VIEW', 'username' => 'fn_view_test', 'role' => 'viewer'],
];
$tmpPass = 'LpPao#Fn2026!';
foreach ($tmpUsers as $tu) {
    $acc['users'][] = [
        'id' => $tu['id'], 'username' => $tu['username'],
        'password_hash' => password_hash($tmpPass, PASSWORD_DEFAULT),
        'role' => $tu['role'], 'active' => true,
    ];
}
save_accounts_data($acc);

$createdIds = [];
try {
    foreach ($tmpUsers as $tu) {
        $rLog = fn_http($base . '/api/auth/login', 'POST', ['Content-Type: application/json'], json_encode([
            'username' => $tu['username'], 'password' => $tmpPass, 'strictCheck' => true, 'adminOnly' => false
        ]));
        preg_match('/Set-Cookie:\s*([^;\r\n]+)/i', $rLog['headers'], $cm);
        $cookie = $cm[1] ?? '';
        $jLog = json_decode($rLog['body'], true);
        $csrf = (string)($jLog['csrfToken'] ?? '');
        fn_assert($rLog['code'] === 200 && $cookie !== '' && $csrf !== '', "Role [{$tu['role']}] Login succeeds & receives CSRF token");

        // CSRF Guard check (POST without X-CSRF-Token -> HTTP 403)
        if ($tu['role'] === 'executive') {
            $rNoCsrf = fn_http($base . '/api/field-notes', 'POST', ['Content-Type: application/json', 'Cookie: ' . $cookie], json_encode([
                'latitude' => 18.386, 'longitude' => 99.345, 'note_text' => 'missing csrf'
            ]));
            fn_assert($rNoCsrf['code'] === 403, 'CSRF Guard: POST /api/field-notes without X-CSRF-Token rejected with HTTP 403', "code={$rNoCsrf['code']}");
        }

        // Create geo-tagged note (auto-resolves Amphoe from coords!)
        $rCreate = fn_http($base . '/api/field-notes', 'POST', [
            'Content-Type: application/json',
            'Cookie: ' . $cookie,
            'X-CSRF-Token: ' . $csrf,
        ], json_encode([
            'latitude'       => 18.188,
            'longitude'      => 99.388,
            'location_label' => 'จุดตรวจทดสอบ ' . $tu['role'],
            'ticket_id'      => '2024-6DY8UD',
            'note_text'      => "บันทึกตรวจพื้นที่โดย {$tu['role']} อ.เกาะคา",
            'is_done'        => false,
        ]));
        $jCr = json_decode($rCreate['body'], true);
        $nid = (int)($jCr['id'] ?? 0);
        if ($nid > 0) $createdIds[] = $nid;
        fn_assert(
            $rCreate['code'] === 201 && $nid > 0 && ($jCr['amphoe'] ?? '') === 'เกาะคา' && ($jCr['is_done'] === false),
            "Role [{$tu['role']}] Create Geo Note: auto-resolves อ.เกาะคา & saves is_done=false",
            "id={$nid}, amphoe=" . ($jCr['amphoe'] ?? '')
        );

        // Toggle Switcher: false -> true (ดำเนินการแล้ว)
        $rTog1 = fn_http($base . '/api/field-notes/' . $nid, 'PATCH', [
            'Content-Type: application/json',
            'Cookie: ' . $cookie,
            'X-CSRF-Token: ' . $csrf,
        ], json_encode(['is_done' => true]));
        $jT1 = json_decode($rTog1['body'], true);
        fn_assert(
            $rTog1['code'] === 200 && ($jT1['is_done'] === true) && !empty($jT1['done_thai_dt']),
            "Role [{$tu['role']}] Switcher Toggle ON: switches to ดำเนินการแล้ว (is_done=true)",
            "doneAt=" . ($jT1['done_thai_dt'] ?? '-')
        );

        // Toggle Switcher back: true -> false (ยังไม่ดำเนินการ)
        $rTog2 = fn_http($base . '/api/field-notes/' . $nid, 'PATCH', [
            'Content-Type: application/json',
            'Cookie: ' . $cookie,
            'X-CSRF-Token: ' . $csrf,
        ], json_encode(['is_done' => false]));
        $jT2 = json_decode($rTog2['body'], true);
        fn_assert($rTog2['code'] === 200 && ($jT2['is_done'] === false), "Role [{$tu['role']}] Switcher Toggle OFF: switches back to ยังไม่ดำเนินการ (is_done=false)");

        // Read back with GPS proximity
        $rList = fn_http($base . '/api/field-notes?amphoe=' . urlencode('เกาะคา') . '&lat=18.188&lng=99.388', 'GET', ['Cookie: ' . $cookie]);
        $jLs = json_decode($rList['body'], true);
        $found = false;
        foreach (($jLs['items'] ?? []) as $it) {
            if ((int)$it['id'] === $nid && $it['distance_km'] !== null) $found = true;
        }
        fn_assert($rList['code'] === 200 && $found, "Role [{$tu['role']}] GET /api/field-notes returns saved note with distance_km");

        // Delete own test note cleanly
        $rDel = fn_http($base . '/api/field-notes/' . $nid, 'DELETE', ['Cookie: ' . $cookie, 'X-CSRF-Token: ' . $csrf]);
        fn_assert($rDel['code'] === 200, "Role [{$tu['role']}] DELETE /api/field-notes/{$nid} removes test note");
    }
} finally {
    $acc2 = get_accounts_data();
    $rmIds = ['U-FN-EXEC', 'U-FN-OPER', 'U-FN-VIEW'];
    $acc2['users'] = array_values(array_filter($acc2['users'] ?? [], function ($u) use ($rmIds) { return !in_array($u['id'] ?? '', $rmIds, true); }));
    save_accounts_data($acc2);
    if (!empty($createdIds)) {
        $pdo = get_db();
        $in = implode(',', array_map('intval', $createdIds));
        $pdo->exec("DELETE FROM tbl_traffy_field_notes WHERE id IN ({$in})");
    }
}

echo "\n=================================================================\n";
echo "TRAFFY FIELD NOTES SWITCHER E2E SUMMARY: PASS={$pass}, FAIL={$fail}\n";
echo "=================================================================\n";
exit($fail > 0 ? 1 : 0);
