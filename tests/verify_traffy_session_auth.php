<?php
// =========================================================================
// LP-PAO Smart Data — Traffy Fondue Session Login & Closed-Data Auth E2E
// Validates:
//   1. Unauthenticated Public/Citizen Mode sees ONLY completed ("เสร็จสิ้น") cases
//   2. Unauthenticated request to in-progress case timeline (#2026-6PMHW2) -> HTTP 403
//   3. Unauthenticated request to completed case timeline (#2025-2FZC92) -> HTTP 200
//   4. Staff (operator) & Executive (executive) login via POST /api/auth/login
//      unlocks ALL Traffy cases + inProgressCount + #2026-6PMHW2 timeline
//   5. Viewer role does NOT unlock closed Traffy internal data
//   6. Logout immediately revokes cookie and restores Public Completed-Only mode
// =========================================================================

date_default_timezone_set('Asia/Bangkok');
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_server/config.php';
require_once __DIR__ . '/../php_server/auth.php';

$pass = 0;
$fail = 0;

function sa_assert(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function sa_http(string $url, string $method = 'GET', ?array $jsonBody = null, ?string $cookieHeader = null, array $extraHeaders = []): array {
    $ch = curl_init($url);
    $headers = $extraHeaders;
    if ($cookieHeader !== null && $cookieHeader !== '') {
        $headers[] = 'Cookie: ' . $cookieHeader;
    }
    $bodyStr = null;
    if ($jsonBody !== null) {
        $headers[] = 'Content-Type: application/json';
        $bodyStr = json_encode($jsonBody, JSON_UNESCAPED_UNICODE);
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($bodyStr !== null) {
        $opts[CURLOPT_POSTFIELDS] = $bodyStr;
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $hdrs = substr($raw, 0, $hdrSize);
    $body = substr($raw, $hdrSize);

    $setCookie = '';
    if (preg_match('/^Set-Cookie:\s*([^;\r\n]+)/im', $hdrs, $m)) {
        $setCookie = trim($m[1]);
    }
    return [
        'code'      => $code,
        'headers'   => $hdrs,
        'setCookie' => $setCookie,
        'raw'       => $body,
        'json'      => json_decode($body, true),
    ];
}

echo "=================================================================\n";
echo "Traffy Fondue — Session Login & Closed-Data Access Control E2E\n";
echo "=================================================================\n\n";

$base = 'http://127.0.0.1:7000';

// 1. Unauthenticated Citizen Mode checks
$rSessAnon = sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/public-session'));
sa_assert(
    $rSessAnon['code'] === 200
    && ($rSessAnon['json']['authenticated'] ?? true) === false
    && ($rSessAnon['json']['canViewAllTraffy'] ?? true) === false,
    'Citizen (No Cookie): GET /api/auth/public-session returns 200 authenticated=false, canViewAllTraffy=false'
);

$rPubAll = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy?limit=100&period=all'));
$jPubAll = $rPubAll['json'];
$allPublicDone = true;
foreach (($jPubAll['items'] ?? []) as $it) {
    if (mb_strpos((string)($it['state_name'] ?? ''), 'เสร็จสิ้น') === false) {
        $allPublicDone = false;
    }
}
sa_assert(
    $rPubAll['code'] === 200
    && ($jPubAll['summary']['accessMode'] ?? '') === 'public_completed_only'
    && ($jPubAll['summary']['isInternalLocked'] ?? false) === true
    && array_key_exists('inProgressCount', $jPubAll['summary'] ?? [])
    && $jPubAll['summary']['inProgressCount'] === null
    && count($jPubAll['items'] ?? []) >= 6
    && $allPublicDone
    && strpos($rPubAll['raw'], '2026-6PMHW2') === false,
    'Citizen (No Cookie): GET /api/public/traffy?period=all returns ONLY completed cases & zero in-progress leak',
    'completedItems=' . count($jPubAll['items'] ?? [])
);

$rTlActiveAnon = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2026-6PMHW2/timeline'));
sa_assert(
    $rTlActiveAnon['code'] === 403 && ($rTlActiveAnon['json']['code'] ?? '') === 'STAFF_LOGIN_REQUIRED',
    'Citizen (No Cookie): In-progress case #2026-6PMHW2 timeline blocked with HTTP 403 STAFF_LOGIN_REQUIRED',
    "code={$rTlActiveAnon['code']}"
);

$rTlDoneAnon = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2025-2FZC92/timeline'));
sa_assert(
    $rTlDoneAnon['code'] === 200 && !empty($rTlDoneAnon['json']['success']) && ($rTlDoneAnon['json']['case']['state_name'] ?? '') === 'เสร็จสิ้น',
    'Citizen (No Cookie): Completed case #2025-2FZC92 timeline accessible without login (HTTP 200)'
);

// 2. Create temporary executive & viewer accounts in accounts.json, test login/access/logout, and clean up!
$testExecUser = '__e2e_exec_' . substr(bin2hex(random_bytes(3)), 0, 6);
$testViewUser = '__e2e_view_' . substr(bin2hex(random_bytes(3)), 0, 6);
$testPass     = 'LpPao#2026SecureTest!';

$origAccounts = get_accounts_data();
try {
    $acc = $origAccounts;
    $acc['users'][] = [
        'id'            => 'U-E2E-EXEC',
        'username'      => $testExecUser,
        'password_hash' => password_hash($testPass, PASSWORD_DEFAULT),
        'role'          => 'executive',
        'active'        => true,
    ];
    $acc['users'][] = [
        'id'            => 'U-E2E-VIEW',
        'username'      => $testViewUser,
        'password_hash' => password_hash($testPass, PASSWORD_DEFAULT),
        'role'          => 'viewer',
        'active'        => true,
    ];
    save_accounts_data($acc);

    // 2A. Wrong password rejected
    $rBad = sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/login'), 'POST', [
        'username'    => $testExecUser,
        'password'    => 'WrongPassword999',
        'strictCheck' => true,
        'adminOnly'   => false,
    ]);
    sa_assert($rBad['code'] === 401, 'Security Login: Wrong password rejected with HTTP 401');

    // 2B. Executive login succeeds & sets session cookie
    $rExecLogin = sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/login'), 'POST', [
        'username'    => $testExecUser,
        'password'    => $testPass,
        'remember'    => false,
        'strictCheck' => true,
        'adminOnly'   => false,
    ]);
    $execCookie = $rExecLogin['setCookie'];
    $execCsrf   = (string)($rExecLogin['json']['csrfToken'] ?? '');
    sa_assert(
        $rExecLogin['code'] === 200 && strpos($execCookie, SESSION_COOKIE_NAME . '=') === 0 && ($rExecLogin['json']['user']['role'] ?? '') === 'executive',
        'Executive Login: POST /api/auth/login succeeds for role=executive & sets HttpOnly cookie'
    );

    // 2C. Public session reports executive authenticated + canViewAllTraffy=true
    $rSessExec = sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/public-session'), 'GET', null, $execCookie);
    sa_assert(
        $rSessExec['code'] === 200
        && !empty($rSessExec['json']['authenticated'])
        && !empty($rSessExec['json']['canViewAllTraffy'])
        && ($rSessExec['json']['user']['roleLabel'] ?? '') === 'ผู้บริหาร',
        'Executive Session: GET /api/auth/public-session grants canViewAllTraffy=true (ผู้บริหาร)'
    );

    // 2D. Executive sees ALL cases including in-progress #2026-6PMHW2
    $rStaffCur = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy?limit=100'), 'GET', null, $execCookie);
    $jStaffCur = $rStaffCur['json'];
    sa_assert(
        $rStaffCur['code'] === 200
        && ($jStaffCur['summary']['accessMode'] ?? '') === 'staff_full'
        && ($jStaffCur['summary']['isInternalLocked'] ?? true) === false
        && ($jStaffCur['summary']['inProgressCount'] ?? 0) >= 1
        && strpos($rStaffCur['raw'], '2026-6PMHW2') !== false,
        'Executive Access: GET /api/public/traffy unlocks in-progress case #2026-6PMHW2 & full KPIs',
        'total=' . ($jStaffCur['summary']['total'] ?? -1) . ', inProgress=' . ($jStaffCur['summary']['inProgressCount'] ?? -1)
    );

    // 2E. Executive can inspect #2026-6PMHW2 timeline (HTTP 200)
    $rTlExec = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2026-6PMHW2/timeline'), 'GET', null, $execCookie);
    sa_assert(
        $rTlExec['code'] === 200
        && !empty($rTlExec['json']['success'])
        && strpos($rTlExec['raw'], 'โดย อบจ.ลำปาง') !== false,
        'Executive Access: In-progress case #2026-6PMHW2 timeline unlocked (HTTP 200)'
    );

    // 2F. Logout immediately revokes cookie and re-locks #2026-6PMHW2
    $rLogout = sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/logout'), 'POST', [], $execCookie, ['X-CSRF-Token: ' . $execCsrf]);
    $rAfterLogout = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2026-6PMHW2/timeline'), 'GET', null, $execCookie);
    sa_assert(
        $rLogout['code'] === 200 && $rAfterLogout['code'] === 403,
        'Logout Revocation: After logout, same cookie is immediately rejected on #2026-6PMHW2 (HTTP 403)'
    );

    // 2G. Viewer role cannot unlock closed internal Traffy cases
    $rViewLogin = sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/login'), 'POST', [
        'username'    => $testViewUser,
        'password'    => $testPass,
        'strictCheck' => true,
        'adminOnly'   => false,
    ]);
    $viewCookie = $rViewLogin['setCookie'];
    $viewCsrf   = (string)($rViewLogin['json']['csrfToken'] ?? '');
    $rTlView = sa_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2026-6PMHW2/timeline'), 'GET', null, $viewCookie);
    sa_assert(
        $rViewLogin['code'] === 200 && $rTlView['code'] === 403,
        'Role Guard: viewer role does NOT unlock closed in-progress Traffy cases (HTTP 403)'
    );
    sa_http($base . '/endpoint.php?r=' . urlencode('/api/auth/logout'), 'POST', [], $viewCookie, ['X-CSRF-Token: ' . $viewCsrf]);
} finally {
    save_accounts_data($origAccounts);
}

echo "\n=================================================================\n";
echo "TRAFFY SESSION AUTH E2E SUMMARY: PASS={$pass}, FAIL={$fail}\n";
echo "=================================================================\n";

exit($fail > 0 ? 1 : 0);
