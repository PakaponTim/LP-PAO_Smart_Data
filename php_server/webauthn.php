<?php
// =========================================================================
// LP-PAO Smart Data — Pure PHP 7.2+ WebAuthn / Passkey Module
// Uses native Smartphone biometrics (Android BiometricPrompt / iOS Face ID
// & Touch ID / Windows Hello) with ZERO MySQL tables and ZERO scan history.
// Only cryptographic Public Keys (SPKI PEM) are bound per user in accounts.json.
// =========================================================================

require_once __DIR__ . '/config.php';

function webauthn_b64url_encode(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function webauthn_b64url_decode(string $str): string {
    $s = strtr(trim($str), '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad > 0) $s .= str_repeat('=', 4 - $pad);
    $dec = base64_decode($s, true);
    return ($dec === false) ? '' : $dec;
}

function webauthn_current_host(): string {
    $host = trim((string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost')));
    if (strpos($host, ',') !== false) {
        $host = trim(explode(',', $host)[0]);
    }
    return $host !== '' ? $host : 'localhost';
}

function webauthn_current_rp_id(): string {
    $host = webauthn_current_host();
    $hostNoPort = preg_replace('/:\d+$/', '', $host);
    $hostNoPort = strtolower(trim((string)$hostNoPort, '[]'));
    return $hostNoPort !== '' ? $hostNoPort : 'localhost';
}

function webauthn_is_ip_host(string $rpId): bool {
    return (bool)filter_var($rpId, FILTER_VALIDATE_IP);
}

function webauthn_expected_origins(): array {
    $host = webauthn_current_host();
    $proto = trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if (strpos($proto, ',') !== false) $proto = trim(explode(',', $proto)[0]);
    $isHttps = (stripos($proto, 'https') !== false) || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $origins = [];
    if ($isHttps) {
        $origins[] = 'https://' . $host;
    } else {
        $origins[] = 'http://' . $host;
        $origins[] = 'https://' . $host;
    }
    $rpId = webauthn_current_rp_id();
    if ($rpId === 'localhost') {
        $origins[] = 'http://' . $host;
        $origins[] = 'https://' . $host;
    }
    return array_values(array_unique($origins));
}

function webauthn_challenges_path(): string {
    return LP_PAO_RUNTIME_DIR . DIRECTORY_SEPARATOR . 'webauthn_challenges.json';
}

function webauthn_store_challenge(string $challengeB64, array $meta): void {
    $now = time();
    update_json_file_atomic(webauthn_challenges_path(), [], function (array $items) use ($challengeB64, $meta, $now) {
        foreach ($items as $k => $v) {
            if (($v['expires'] ?? 0) <= $now) unset($items[$k]);
        }
        $items[$challengeB64] = array_merge($meta, [
            'created' => $now,
            'expires' => $now + 300,
        ]);
        return $items;
    });
}

function webauthn_consume_challenge(string $challengeB64, string $expectedType): ?array {
    $now = time();
    $found = null;
    update_json_file_atomic(webauthn_challenges_path(), [], function (array $items) use ($challengeB64, $expectedType, $now, &$found) {
        foreach ($items as $k => $v) {
            if (($v['expires'] ?? 0) <= $now) unset($items[$k]);
        }
        if (isset($items[$challengeB64]) && ($items[$challengeB64]['type'] ?? '') === $expectedType) {
            $found = $items[$challengeB64];
            unset($items[$challengeB64]);
        }
        return $items;
    });
    return $found;
}

// =========================================================================
// Minimal RFC 7049 CBOR Decoder (for WebAuthn attestationObject & COSE keys)
// =========================================================================
function webauthn_cbor_read_length(string $bin, int &$offset, int $ai): int {
    $len = strlen($bin);
    if ($ai < 24) return $ai;
    if ($ai === 24) {
        if ($offset + 1 > $len) throw new RuntimeException('CBOR EOF (1B)');
        $v = ord($bin[$offset]);
        $offset += 1;
        return $v;
    }
    if ($ai === 25) {
        if ($offset + 2 > $len) throw new RuntimeException('CBOR EOF (2B)');
        $u = unpack('n', substr($bin, $offset, 2));
        $offset += 2;
        return (int)$u[1];
    }
    if ($ai === 26) {
        if ($offset + 4 > $len) throw new RuntimeException('CBOR EOF (4B)');
        $u = unpack('N', substr($bin, $offset, 4));
        $offset += 4;
        return (int)$u[1];
    }
    if ($ai === 27) {
        if ($offset + 8 > $len) throw new RuntimeException('CBOR EOF (8B)');
        $u = unpack('J', substr($bin, $offset, 8));
        $offset += 8;
        return (int)$u[1];
    }
    throw new RuntimeException('Unsupported CBOR additional info: ' . $ai);
}

function webauthn_cbor_decode(string $bin, int &$offset = 0) {
    $len = strlen($bin);
    if ($offset >= $len) throw new RuntimeException('CBOR unexpected EOF');
    $ib = ord($bin[$offset++]);
    $mt = $ib >> 5;
    $ai = $ib & 0x1F;

    if ($mt === 0) {
        return webauthn_cbor_read_length($bin, $offset, $ai);
    }
    if ($mt === 1) {
        return -1 - webauthn_cbor_read_length($bin, $offset, $ai);
    }
    if ($mt === 2 || $mt === 3) {
        $n = webauthn_cbor_read_length($bin, $offset, $ai);
        if ($offset + $n > $len) throw new RuntimeException('CBOR string EOF');
        $s = substr($bin, $offset, $n);
        $offset += $n;
        return $s;
    }
    if ($mt === 4) {
        $n = webauthn_cbor_read_length($bin, $offset, $ai);
        $arr = [];
        for ($i = 0; $i < $n; $i++) {
            $arr[] = webauthn_cbor_decode($bin, $offset);
        }
        return $arr;
    }
    if ($mt === 5) {
        $n = webauthn_cbor_read_length($bin, $offset, $ai);
        $map = [];
        for ($i = 0; $i < $n; $i++) {
            $k = webauthn_cbor_decode($bin, $offset);
            $v = webauthn_cbor_decode($bin, $offset);
            $map[$k] = $v;
        }
        return $map;
    }
    if ($mt === 6) {
        webauthn_cbor_read_length($bin, $offset, $ai);
        return webauthn_cbor_decode($bin, $offset);
    }
    if ($mt === 7) {
        if ($ai === 20) return false;
        if ($ai === 21) return true;
        if ($ai === 22 || $ai === 23) return null;
        if ($ai === 24) { $offset += 1; return null; }
        if ($ai === 25) { $offset += 2; return null; }
        if ($ai === 26) { $offset += 4; return null; }
        if ($ai === 27) { $offset += 8; return null; }
    }
    throw new RuntimeException('Unsupported CBOR major type: ' . $mt);
}

function webauthn_der_len(int $len): string {
    if ($len < 128) return chr($len);
    $bytes = '';
    $n = $len;
    while ($n > 0) {
        $bytes = chr($n & 0xFF) . $bytes;
        $n >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function webauthn_der_seq(string $content): string {
    return "\x30" . webauthn_der_len(strlen($content)) . $content;
}

function webauthn_der_int(string $rawBigEndian): string {
    $b = ltrim($rawBigEndian, "\x00");
    if ($b === '') $b = "\x00";
    if ((ord($b[0]) & 0x80) !== 0) $b = "\x00" . $b;
    return "\x02" . webauthn_der_len(strlen($b)) . $b;
}

function webauthn_der_bitstr(string $content): string {
    return "\x03" . webauthn_der_len(strlen($content) + 1) . "\x00" . $content;
}

function webauthn_cose_to_pem(array $cose): array {
    $kty = (int)($cose[1] ?? 0);
    $alg = (int)($cose[3] ?? 0);

    // ES256: kty=2 (EC2), alg=-7, crv=1 (P-256)
    if ($kty === 2 && $alg === -7) {
        $crv = (int)($cose[-1] ?? 0);
        $x = (string)($cose[-2] ?? '');
        $y = (string)($cose[-3] ?? '');
        if ($crv !== 1 || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException('Invalid EC2 P-256 COSE key');
        }
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004') . $x . $y;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return ['alg' => -7, 'pem' => $pem];
    }

    // RS256: kty=3 (RSA), alg=-257
    if ($kty === 3 && $alg === -257) {
        $n = (string)($cose[-1] ?? '');
        $e = (string)($cose[-2] ?? '');
        if ($n === '' || $e === '') {
            throw new RuntimeException('Invalid RSA COSE key');
        }
        $rsaPub = webauthn_der_seq(webauthn_der_int($n) . webauthn_der_int($e));
        $algId = hex2bin('300d06092a864886f70d0101010500');
        $spki = webauthn_der_seq($algId . webauthn_der_bitstr($rsaPub));
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return ['alg' => -257, 'pem' => $pem];
    }

    throw new RuntimeException('Unsupported WebAuthn COSE algorithm: kty=' . $kty . ' alg=' . $alg);
}

function webauthn_parse_auth_data(string $authData, bool $expectAttested): array {
    if (strlen($authData) < 37) {
        throw new RuntimeException('authenticatorData too short');
    }
    $rpIdHash = substr($authData, 0, 32);
    $flags = ord($authData[32]);
    $up = ($flags & 0x01) !== 0;
    $uv = ($flags & 0x04) !== 0;
    $at = ($flags & 0x40) !== 0;
    $signCountArr = unpack('N', substr($authData, 33, 4));
    $signCount = (int)$signCountArr[1];

    $out = [
        'rpIdHash'  => $rpIdHash,
        'flags'     => $flags,
        'up'        => $up,
        'uv'        => $uv,
        'at'        => $at,
        'signCount' => $signCount,
    ];

    if ($expectAttested) {
        if (!$at || strlen($authData) < 55) {
            throw new RuntimeException('Missing attestedCredentialData');
        }
        $credIdLenArr = unpack('n', substr($authData, 53, 2));
        $credIdLen = (int)$credIdLenArr[1];
        if (strlen($authData) < 55 + $credIdLen) {
            throw new RuntimeException('Truncated credentialId');
        }
        $credId = substr($authData, 55, $credIdLen);
        $coseOffset = 55 + $credIdLen;
        $coseKey = webauthn_cbor_decode($authData, $coseOffset);
        if (!is_array($coseKey)) {
            throw new RuntimeException('Invalid COSE public key map');
        }
        $out['credentialId'] = $credId;
        $out['coseKey'] = $coseKey;
    }

    return $out;
}

function webauthn_verify_client_data(string $clientDataRaw, string $expectedType, string $expectedChallengeB64): array {
    $cd = json_decode($clientDataRaw, true);
    if (!is_array($cd)) {
        throw new RuntimeException('Invalid clientDataJSON');
    }
    if (($cd['type'] ?? '') !== $expectedType) {
        throw new RuntimeException('clientDataJSON type mismatch');
    }
    $gotChallenge = (string)($cd['challenge'] ?? '');
    if ($gotChallenge === '' || !hash_equals($expectedChallengeB64, $gotChallenge)) {
        throw new RuntimeException('Challenge mismatch or expired');
    }
    $origin = (string)($cd['origin'] ?? '');
    $expectedOrigins = webauthn_expected_origins();
    if (!in_array($origin, $expectedOrigins, true)) {
        throw new RuntimeException('Origin mismatch: ' . $origin);
    }
    return $cd;
}

function webauthn_handle_routes(string $method, string $path, array $body): bool {
    $rpId = webauthn_current_rp_id();
    $isIp = webauthn_is_ip_host($rpId);
    $opensslReady = extension_loaded('openssl') && defined('OPENSSL_ALGO_SHA256');

    // 1. GET /api/auth/passkey/status — public + user passkey summary (no biometric data, no history)
    if ($path === '/api/auth/passkey/status' && $method === 'GET') {
        $acc = get_accounts_data();
        $sess = get_current_user_session();
        $loggedInUser = (!empty($sess['fromCookie']) && !empty($sess['user'])) ? $sess['user'] : null;

        $totalForRp = 0;
        $myKeys = [];
        foreach (($acc['users'] ?? []) as $u) {
            if (empty($u['active'])) continue;
            $pks = is_array($u['passkeys'] ?? null) ? $u['passkeys'] : [];
            foreach ($pks as $pk) {
                if (($pk['rp_id'] ?? '') === $rpId) {
                    $totalForRp++;
                }
                if ($loggedInUser && ($u['id'] ?? '') === ($loggedInUser['id'] ?? '')) {
                    $myKeys[] = [
                        'id'           => (string)($pk['id'] ?? ''),
                        'device_label' => (string)($pk['device_label'] ?? 'อุปกรณ์ที่ผูกไว้'),
                        'rp_id'        => (string)($pk['rp_id'] ?? ''),
                        'same_domain'  => (($pk['rp_id'] ?? '') === $rpId),
                        'created_at'   => (string)($pk['created_at'] ?? ''),
                    ];
                }
            }
        }

        send_json([
            'success'           => true,
            'supported'         => $opensslReady,
            'rpId'              => $rpId,
            'isIpHost'          => $isIp,
            'hasAnyPasskeys'    => $totalForRp > 0,
            'passkeyCountForRp' => $totalForRp,
            'authenticated'     => $loggedInUser !== null,
            'myPasskeys'        => $myKeys,
        ]);
        return true;
    }

    // 2. POST /api/auth/passkey/register-options (Logged-in user + CSRF)
    if ($path === '/api/auth/passkey/register-options' && $method === 'POST') {
        $sess = get_current_user_session();
        if (empty($sess['fromCookie']) || empty($sess['user'])) {
            send_json(['error' => 'กรุณาเข้าสู่ระบบก่อนผูกอุปกรณ์สแกนใบหน้า / ลายนิ้วมือ'], 401);
        }
        if (!$opensslReady) {
            send_json(['error' => 'เซิร์ฟเวอร์ยังไม่เปิดใช้งาน OpenSSL'], 500);
        }
        if ($isIp) {
            send_json(['error' => 'เบราว์เซอร์ไม่รองรับ Passkey บน IP โดยตรง กรุณาเปิดผ่าน https:// โดเมนของหน่วยงาน หรือ http://localhost'], 400);
        }
        $user = $sess['user'];
        $challengeB64 = webauthn_b64url_encode(random_bytes(32));
        webauthn_store_challenge($challengeB64, [
            'type'    => 'register',
            'user_id' => (string)($user['id'] ?? ''),
            'rp_id'   => $rpId,
        ]);

        $acc = get_accounts_data();
        $exclude = [];
        foreach (($acc['users'] ?? []) as $u) {
            if (($u['id'] ?? '') !== ($user['id'] ?? '')) continue;
            foreach (($u['passkeys'] ?? []) as $pk) {
                if (($pk['rp_id'] ?? '') === $rpId && !empty($pk['credential_id'])) {
                    $exclude[] = ['type' => 'public-key', 'id' => (string)$pk['credential_id']];
                }
            }
        }

        send_json([
            'success' => true,
            'options' => [
                'challenge' => $challengeB64,
                'rp' => [
                    'name' => 'LP-PAO Smart Data (อบจ.ลำปาง)',
                    'id'   => $rpId,
                ],
                'user' => [
                    'id'          => webauthn_b64url_encode((string)($user['id'] ?? $user['username'])),
                    'name'        => (string)($user['username'] ?? 'staff'),
                    'displayName' => (string)($user['username'] ?? 'staff') . ' (' . auth_role_label_th((string)($user['role'] ?? 'viewer')) . ')',
                ],
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => -7],
                    ['type' => 'public-key', 'alg' => -257],
                ],
                'timeout' => 60000,
                'attestation' => 'none',
                'excludeCredentials' => $exclude,
                'authenticatorSelection' => [
                    'authenticatorAttachment' => 'platform',
                    'residentKey'             => 'preferred',
                    'requireResidentKey'      => false,
                    'userVerification'        => 'required',
                ],
            ],
        ]);
        return true;
    }

    // 3. POST /api/auth/passkey/register-verify (Logged-in user + CSRF)
    if ($path === '/api/auth/passkey/register-verify' && $method === 'POST') {
        $sess = get_current_user_session();
        if (empty($sess['fromCookie']) || empty($sess['user'])) {
            send_json(['error' => 'กรุณาเข้าสู่ระบบก่อนผูกอุปกรณ์'], 401);
        }
        $user = $sess['user'];
        $challengeB64 = trim((string)($body['challenge'] ?? ''));
        $clientDataRaw = webauthn_b64url_decode((string)($body['clientDataJSON'] ?? ''));
        $attObjRaw = webauthn_b64url_decode((string)($body['attestationObject'] ?? ''));
        $deviceLabel = trim((string)($body['deviceLabel'] ?? ''));
        if ($deviceLabel === '') $deviceLabel = 'สมาร์ทโฟน / อุปกรณ์นี้';
        if (function_exists('mb_substr')) $deviceLabel = mb_substr($deviceLabel, 0, 60, 'UTF-8');

        $chRec = webauthn_consume_challenge($challengeB64, 'register');
        if (!$chRec || ($chRec['user_id'] ?? '') !== (string)($user['id'] ?? '')) {
            send_json(['error' => 'คำขอผูกอุปกรณ์หมดอายุหรือไม่ถูกต้อง กรุณาลองใหม่'], 400);
        }

        try {
            webauthn_verify_client_data($clientDataRaw, 'webauthn.create', $challengeB64);
            $off = 0;
            $attObj = webauthn_cbor_decode($attObjRaw, $off);
            if (!is_array($attObj) || empty($attObj['authData'])) {
                throw new RuntimeException('Invalid attestationObject');
            }
            $parsed = webauthn_parse_auth_data((string)$attObj['authData'], true);
            $expectedRpHash = hash('sha256', (string)$chRec['rp_id'], true);
            if (!hash_equals($expectedRpHash, $parsed['rpIdHash'])) {
                throw new RuntimeException('RP ID hash mismatch');
            }
            if (!$parsed['up']) {
                throw new RuntimeException('User presence flag not set');
            }
            $keyInfo = webauthn_cose_to_pem($parsed['coseKey']);
            $credIdB64 = webauthn_b64url_encode($parsed['credentialId']);

            $acc = get_accounts_data();
            $saved = false;
            $newPkId = 'PK-' . bin2hex(random_bytes(5));
            foreach ($acc['users'] as &$u) {
                if (($u['id'] ?? '') !== ($user['id'] ?? '')) continue;
                if (!isset($u['passkeys']) || !is_array($u['passkeys'])) $u['passkeys'] = [];
                foreach ($u['passkeys'] as $existing) {
                    if (($existing['credential_id'] ?? '') === $credIdB64) {
                        send_json(['success' => true, 'alreadyRegistered' => true, 'id' => $existing['id'] ?? $newPkId]);
                    }
                }
                $u['passkeys'][] = [
                    'id'             => $newPkId,
                    'credential_id'  => $credIdB64,
                    'public_key_pem' => $keyInfo['pem'],
                    'alg'            => $keyInfo['alg'],
                    'sign_count'     => (int)$parsed['signCount'],
                    'rp_id'          => (string)$chRec['rp_id'],
                    'device_label'   => $deviceLabel,
                    'created_at'     => date('c'),
                ];
                $saved = true;
                break;
            }
            unset($u);

            if (!$saved) {
                send_json(['error' => 'ไม่พบบัญชีผู้ใช้ในระบบ (กรุณาสร้างบัญชีผ่านหน้าจัดการบัญชีก่อน)'], 404);
            }
            save_accounts_data($acc);
            send_json([
                'success'      => true,
                'id'           => $newPkId,
                'device_label' => $deviceLabel,
                'rp_id'        => (string)$chRec['rp_id'],
            ], 201);
            return true;
        } catch (Throwable $e) {
            send_json(['error' => 'ยืนยันการผูก Passkey ไม่สำเร็จ: ' . $e->getMessage()], 400);
        }
    }

    // 4. POST /api/auth/passkey/login-options (Public)
    if ($path === '/api/auth/passkey/login-options' && $method === 'POST') {
        if (!$opensslReady) {
            send_json(['error' => 'เซิร์ฟเวอร์ยังไม่เปิดใช้งาน OpenSSL'], 500);
        }
        if ($isIp) {
            send_json(['error' => 'เบราว์เซอร์ไม่รองรับ Passkey บน IP โดยตรง กรุณาเปิดผ่าน https:// โดเมนของหน่วยงาน หรือ http://localhost'], 400);
        }
        $reqUser = trim((string)($body['username'] ?? ''));
        $adminOnly = !empty($body['adminOnly']);
        $acc = get_accounts_data();
        $allow = [];
        foreach (($acc['users'] ?? []) as $u) {
            if (empty($u['active'])) continue;
            if ($adminOnly && ($u['role'] ?? '') !== 'admin') continue;
            if ($reqUser !== '' && strcasecmp((string)($u['username'] ?? ''), $reqUser) !== 0) continue;
            foreach (($u['passkeys'] ?? []) as $pk) {
                if (($pk['rp_id'] ?? '') === $rpId && !empty($pk['credential_id'])) {
                    $allow[] = ['type' => 'public-key', 'id' => (string)$pk['credential_id']];
                }
            }
        }
        if (empty($allow)) {
            send_json([
                'error' => $reqUser !== ''
                    ? 'บัญชีนี้ยังไม่ได้ผูก Face ID / ลายนิ้วมือ บนโดเมนนี้ กรุณาเข้าสู่ระบบด้วยรหัสผ่านก่อนแล้วกด "ผูกเครื่องนี้"'
                    : 'ยังไม่มีเครื่องที่ผูก Face ID / ลายนิ้วมือ บนโดเมนนี้ กรุณาเข้าสู่ระบบด้วยรหัสผ่านก่อนแล้วกด "ผูกเครื่องนี้"',
                'code' => 'NO_PASSKEYS',
            ], 404);
        }

        $challengeB64 = webauthn_b64url_encode(random_bytes(32));
        webauthn_store_challenge($challengeB64, [
            'type'      => 'login',
            'rp_id'     => $rpId,
            'adminOnly' => $adminOnly,
        ]);

        send_json([
            'success' => true,
            'options' => [
                'challenge'        => $challengeB64,
                'rpId'             => $rpId,
                'timeout'          => 60000,
                'userVerification' => 'required',
                'allowCredentials' => $allow,
            ],
        ]);
        return true;
    }

    // 5. POST /api/auth/passkey/login-verify (Public — verifies cryptographic signature, zero biometric history stored)
    if ($path === '/api/auth/passkey/login-verify' && $method === 'POST') {
        $challengeB64 = trim((string)($body['challenge'] ?? ''));
        $credIdB64 = trim((string)($body['credentialId'] ?? ''));
        $clientDataRaw = webauthn_b64url_decode((string)($body['clientDataJSON'] ?? ''));
        $authDataRaw = webauthn_b64url_decode((string)($body['authenticatorData'] ?? ''));
        $sigRaw = webauthn_b64url_decode((string)($body['signature'] ?? ''));
        $remember = !isset($body['remember']) || !empty($body['remember']);

        $chRec = webauthn_consume_challenge($challengeB64, 'login');
        if (!$chRec) {
            send_json(['error' => 'คำขอสแกนหมดอายุหรือไม่ถูกต้อง กรุณาลองใหม่'], 400);
        }

        try {
            webauthn_verify_client_data($clientDataRaw, 'webauthn.get', $challengeB64);
            $parsed = webauthn_parse_auth_data($authDataRaw, false);
            $expectedRpHash = hash('sha256', (string)$chRec['rp_id'], true);
            if (!hash_equals($expectedRpHash, $parsed['rpIdHash'])) {
                throw new RuntimeException('RP ID hash mismatch');
            }
            if (!$parsed['up']) {
                throw new RuntimeException('User presence required');
            }

            $acc = get_accounts_data();
            $matchedUser = null;
            $matchedPkIdx = -1;
            $matchedUserIdx = -1;
            foreach ($acc['users'] as $ui => $u) {
                if (empty($u['active'])) continue;
                foreach (($u['passkeys'] ?? []) as $pi => $pk) {
                    if (($pk['credential_id'] ?? '') === $credIdB64 && ($pk['rp_id'] ?? '') === (string)$chRec['rp_id']) {
                        $matchedUser = $u;
                        $matchedUserIdx = $ui;
                        $matchedPkIdx = $pi;
                        break 2;
                    }
                }
            }

            if (!$matchedUser) {
                send_json(['error' => 'ไม่พบกุญแจอุปกรณ์นี้ในระบบ หรือบัญชีถูกปิดใช้งาน'], 401);
            }
            if (!empty($chRec['adminOnly']) && ($matchedUser['role'] ?? '') !== 'admin') {
                send_json(['error' => 'สงวนสิทธิ์เฉพาะผู้ดูแลระบบ (Admin) เท่านั้น'], 403);
            }

            $pkRecord = $acc['users'][$matchedUserIdx]['passkeys'][$matchedPkIdx];
            $pem = (string)($pkRecord['public_key_pem'] ?? '');
            $signedData = $authDataRaw . hash('sha256', $clientDataRaw, true);
            $ok = openssl_verify($signedData, $sigRaw, $pem, OPENSSL_ALGO_SHA256);
            if ($ok !== 1) {
                send_json(['error' => 'ลายเซ็นความปลอดภัยของอุปกรณ์ไม่ถูกต้อง'], 401);
            }

            $prevCount = (int)($pkRecord['sign_count'] ?? 0);
            $newCount = (int)$parsed['signCount'];
            if ($prevCount > 0 && $newCount > 0 && $newCount <= $prevCount) {
                send_json(['error' => 'ตรวจพบความผิดปกติของตัวนับความปลอดภัย (Cloned key suspected)'], 401);
            }
            if ($newCount > $prevCount) {
                $acc['users'][$matchedUserIdx]['passkeys'][$matchedPkIdx]['sign_count'] = $newCount;
                save_accounts_data($acc);
            }

            $userObj = [
                'id'       => (string)($matchedUser['id'] ?? ''),
                'username' => (string)($matchedUser['username'] ?? ''),
                'role'     => (string)($matchedUser['role'] ?? 'viewer'),
            ];
            $issued = auth_issue_session_for_user($userObj, $remember);
            send_json(array_merge(['success' => true, 'method' => 'passkey'], $issued));
            return true;
        } catch (Throwable $e) {
            send_json(['error' => 'ยืนยันตัวตนด้วย Passkey ไม่สำเร็จ: ' . $e->getMessage()], 401);
        }
    }

    // 6. DELETE /api/auth/passkey/{id} (Logged-in user removes their own bound device)
    if (preg_match('#^/api/auth/passkey/([^/]+)$#', $path, $m) && $method === 'DELETE') {
        $sess = get_current_user_session();
        if (empty($sess['fromCookie']) || empty($sess['user'])) {
            send_json(['error' => 'กรุณาเข้าสู่ระบบก่อน'], 401);
        }
        $pkId = $m[1];
        $userId = (string)($sess['user']['id'] ?? '');
        $acc = get_accounts_data();
        $removed = false;
        foreach ($acc['users'] as &$u) {
            if (($u['id'] ?? '') !== $userId) continue;
            $before = count($u['passkeys'] ?? []);
            $u['passkeys'] = array_values(array_filter($u['passkeys'] ?? [], function ($pk) use ($pkId) {
                return (string)($pk['id'] ?? '') !== $pkId;
            }));
            $removed = count($u['passkeys']) < $before;
            break;
        }
        unset($u);
        if (!$removed) {
            send_json(['error' => 'ไม่พบอุปกรณ์ที่ต้องการลบ'], 404);
        }
        save_accounts_data($acc);
        send_json(['success' => true]);
        return true;
    }

    return false;
}
