<?php
// End-to-End Cryptographic Verification for LP-PAO WebAuthn / Passkey (PHP 7.2+)
require_once __DIR__ . '/../php_server/auth.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] {$label}" . ($detail ? " -> {$detail}" : '') . "\n"; }
    else { $fail++; echo "[FAIL] {$label}" . ($detail ? " -> {$detail}" : '') . "\n"; }
}

function cbor_uint(int $mt, int $n): string {
    $p = $mt << 5;
    if ($n < 24) return chr($p | $n);
    if ($n < 256) return chr($p | 24) . chr($n);
    return chr($p | 25) . pack('n', $n);
}
function cbor_bstr(string $s): string { return cbor_uint(2, strlen($s)) . $s; }
function cbor_tstr(string $s): string { return cbor_uint(3, strlen($s)) . $s; }
function cbor_int(int $n): string { return $n >= 0 ? cbor_uint(0, $n) : cbor_uint(1, -1 - $n); }

function http_call(string $method, string $route, ?array $body, array &$cookies, array $headers = []): array {
    $url = 'http://localhost:7000/endpoint.php?r=' . urlencode($route);
    $hdrs = ['Accept: application/json'];
    if ($body !== null) $hdrs[] = 'Content-Type: application/json';
    if (!empty($cookies)) {
        $pairs = [];
        foreach ($cookies as $k => $v) $pairs[] = "{$k}={$v}";
        $hdrs[] = 'Cookie: ' . implode('; ', $pairs);
    }
    foreach ($headers as $k => $v) $hdrs[] = "{$k}: {$v}";
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $hdrs),
            'content' => $body !== null ? json_encode($body) : '',
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        if (stripos($h, 'Set-Cookie:') === 0 && preg_match('/Set-Cookie:\s*([^=;\s]+)=([^;\s]*)/i', $h, $cm)) {
            if ($cm[2] === '') unset($cookies[$cm[1]]);
            else $cookies[$cm[1]] = $cm[2];
        }
    }
    return ['status' => $status, 'json' => json_decode((string)$raw, true) ?: [], 'raw' => (string)$raw];
}

// Create temporary executive user
$testUserId = 'U-PK-TEST-' . bin2hex(random_bytes(3));
$testUsername = 'pk_test_exec';
$testPass = 'LpPao#Pk2026!';
$acc = get_accounts_data();
$acc['users'] = array_values(array_filter($acc['users'], function ($u) use ($testUsername) {
    return ($u['username'] ?? '') !== $testUsername;
}));
$acc['users'][] = [
    'id' => $testUserId,
    'username' => $testUsername,
    'password_hash' => password_hash($testPass, PASSWORD_DEFAULT),
    'role' => 'executive',
    'active' => true,
];
save_accounts_data($acc);

try {
    $cookies = [];

    // 1. Unauthenticated register-options -> HTTP 401
    $r1 = http_call('POST', '/api/auth/passkey/register-options', [], $cookies);
    ok($r1['status'] === 401, 'PK-01 Unauthenticated register-options rejected with HTTP 401', "status={$r1['status']}");

    // 2. Password login -> get cookie + CSRF
    $r2 = http_call('POST', '/api/auth/login', ['username' => $testUsername, 'password' => $testPass, 'strictCheck' => true], $cookies);
    $csrf = (string)($r2['json']['csrfToken'] ?? '');
    ok($r2['status'] === 200 && $csrf !== '', 'PK-02 Password login issues session cookie + CSRF');

    // 3. Register options -> get 32B challenge + rp.id=localhost
    $r3 = http_call('POST', '/api/auth/passkey/register-options', [], $cookies, ['X-CSRF-Token' => $csrf]);
    $regChallenge = (string)($r3['json']['options']['challenge'] ?? '');
    $rpId = (string)($r3['json']['options']['rp']['id'] ?? '');
    ok($r3['status'] === 200 && $regChallenge !== '' && $rpId === 'localhost', 'PK-03 register-options returns challenge & rpId=localhost', "rpId={$rpId}");

    // 4. Generate real EC P-256 keypair (simulating Android Keystore / iOS Secure Enclave)
    $cnfPath = 'C:/laragon/bin/php/php-7.2.19-Win32-VC15-x64/extras/ssl/openssl.cnf';
    $ecOpts = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    if (file_exists($cnfPath)) $ecOpts['config'] = $cnfPath;
    $ecKey = openssl_pkey_new($ecOpts);
    $det = openssl_pkey_get_details($ecKey);
    $x = str_pad($det['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($det['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    $credIdBin = random_bytes(32);
    $credIdB64 = webauthn_b64url_encode($credIdBin);

    // Build real COSE ES256 map: {1:2, 3:-7, -1:1, -2:x, -3:y}
    $coseMap = cbor_uint(5, 5)
        . cbor_int(1) . cbor_int(2)
        . cbor_int(3) . cbor_int(-7)
        . cbor_int(-1) . cbor_int(1)
        . cbor_int(-2) . cbor_bstr($x)
        . cbor_int(-3) . cbor_bstr($y);

    $authDataReg = hash('sha256', 'localhost', true)
        . chr(0x45) // UP | UV | AT
        . pack('N', 1)
        . str_repeat("\x00", 16) // AAGUID
        . pack('n', strlen($credIdBin))
        . $credIdBin
        . $coseMap;

    $attObjBin = cbor_uint(5, 2)
        . cbor_tstr('fmt') . cbor_tstr('none')
        . cbor_tstr('authData') . cbor_bstr($authDataReg);

    $clientDataReg = json_encode([
        'type' => 'webauthn.create',
        'challenge' => $regChallenge,
        'origin' => 'http://localhost:7000',
    ]);

    $r4 = http_call('POST', '/api/auth/passkey/register-verify', [
        'challenge' => $regChallenge,
        'clientDataJSON' => webauthn_b64url_encode($clientDataReg),
        'attestationObject' => webauthn_b64url_encode($attObjBin),
        'deviceLabel' => 'Android Pixel Test (Biometric)',
    ], $cookies, ['X-CSRF-Token' => $csrf]);
    $pkId = (string)($r4['json']['id'] ?? '');
    ok($r4['status'] === 201 && $pkId !== '', 'PK-04 register-verify decodes CBOR/COSE ES256 and binds Public Key only', "id={$pkId}");

    // 5. Logout & check public status
    http_call('POST', '/api/auth/logout', [], $cookies, ['X-CSRF-Token' => $csrf]);
    $cookies = [];
    $r5 = http_call('GET', '/api/auth/passkey/status', null, $cookies);
    ok($r5['status'] === 200 && !empty($r5['json']['hasAnyPasskeys']), 'PK-05 Passkey status reports bound device for rpId=localhost');

    // 6. Request login-options
    $r6 = http_call('POST', '/api/auth/passkey/login-options', ['username' => $testUsername], $cookies);
    $loginChallenge = (string)($r6['json']['options']['challenge'] ?? '');
    ok($r6['status'] === 200 && $loginChallenge !== '', 'PK-06 login-options issues single-use challenge');

    // 7. Sign assertion with real EC P-256 private key -> login-verify succeeds & sets HttpOnly cookie!
    $clientDataLogin = json_encode([
        'type' => 'webauthn.get',
        'challenge' => $loginChallenge,
        'origin' => 'http://localhost:7000',
    ]);
    $authDataLogin = hash('sha256', 'localhost', true) . chr(0x05) . pack('N', 2);
    $signedPayload = $authDataLogin . hash('sha256', $clientDataLogin, true);
    $sig = '';
    openssl_sign($signedPayload, $sig, $ecKey, OPENSSL_ALGO_SHA256);

    $r7 = http_call('POST', '/api/auth/passkey/login-verify', [
        'challenge' => $loginChallenge,
        'credentialId' => $credIdB64,
        'clientDataJSON' => webauthn_b64url_encode($clientDataLogin),
        'authenticatorData' => webauthn_b64url_encode($authDataLogin),
        'signature' => webauthn_b64url_encode($sig),
        'remember' => true,
    ], $cookies);
    $newCsrf = (string)($r7['json']['csrfToken'] ?? '');
    ok($r7['status'] === 200 && !empty($r7['json']['success']) && ($r7['json']['user']['username'] ?? '') === $testUsername && !empty($cookies), 'PK-07 login-verify validates ECDSA P-256 signature & issues HttpOnly session');

    // 8. Replay same consumed challenge -> MUST fail HTTP 400
    $r8 = http_call('POST', '/api/auth/passkey/login-verify', [
        'challenge' => $loginChallenge,
        'credentialId' => $credIdB64,
        'clientDataJSON' => webauthn_b64url_encode($clientDataLogin),
        'authenticatorData' => webauthn_b64url_encode($authDataLogin),
        'signature' => webauthn_b64url_encode($sig),
    ], $cookies);
    ok($r8['status'] === 400, 'PK-08 Replay of consumed challenge strictly blocked (HTTP 400)', "status={$r8['status']}");

    // 9. Tampered signature -> MUST fail HTTP 401
    $anon = [];
    $r9a = http_call('POST', '/api/auth/passkey/login-options', ['username' => $testUsername], $anon);
    $ch9 = (string)($r9a['json']['options']['challenge'] ?? '');
    $cd9 = json_encode(['type' => 'webauthn.get', 'challenge' => $ch9, 'origin' => 'http://localhost:7000']);
    $ad9 = hash('sha256', 'localhost', true) . chr(0x05) . pack('N', 3);
    $badSig = $sig;
    $badSig[strlen($badSig) - 1] = chr(ord($badSig[strlen($badSig) - 1]) ^ 0xFF);
    $r9 = http_call('POST', '/api/auth/passkey/login-verify', [
        'challenge' => $ch9,
        'credentialId' => $credIdB64,
        'clientDataJSON' => webauthn_b64url_encode($cd9),
        'authenticatorData' => webauthn_b64url_encode($ad9),
        'signature' => webauthn_b64url_encode($badSig),
    ], $anon);
    ok($r9['status'] === 401, 'PK-09 Tampered ECDSA signature strictly rejected (HTTP 401)', "status={$r9['status']}");

    // 10. Delete passkey via authenticated DELETE with CSRF
    $r10 = http_call('DELETE', '/api/auth/passkey/' . $pkId, null, $cookies, ['X-CSRF-Token' => $newCsrf]);
    ok($r10['status'] === 200 && !empty($r10['json']['success']), 'PK-10 Authenticated user can delete bound Passkey cleanly');

    echo "\nWEBAUTHN PASSKEY VERIFICATION SUMMARY: PASS={$pass}, FAIL={$fail}\n";
    exit($fail > 0 ? 1 : 0);
} finally {
    $acc = get_accounts_data();
    $acc['users'] = array_values(array_filter($acc['users'], function ($u) use ($testUserId) {
        return ($u['id'] ?? '') !== $testUserId;
    }));
    save_accounts_data($acc);
}
