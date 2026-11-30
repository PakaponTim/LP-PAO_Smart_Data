<?php
// =========================================================================
// Water_System2 — Secure Public Dashboard & Inter-Agency Open Data API
// Security Controls:
//   - Strict Zero-PII & Zero-Secret Redaction (phone/ID/email/LINE scrubbed)
//   - Read-only allowlisted DTO projection (raw_timeline & secrets excluded)
//   - Sliding-window IP / API-Key Rate Limiting (HTTP 429 + X-RateLimit-*)
//   - SHA-256 hashed Inter-Agency API Keys (`X-API-Key` -> agency/* routes)
//   - Automatic Cloud Snapshot fallback when MySQL is unreachable
// =========================================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/collectors_transform.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/backup_manager.php';
require_once __DIR__ . '/system_log.php';

function public_scrub_text(string $text, int $maxLen = 200): string {
    return transform_scrub_pii_text($text, $maxLen);
}

function public_safe_photo_url(string $url): string {
    $u = trim($url);
    if ($u === '') return '';
    if (preg_match('#^https://(?:storage\.googleapis\.com/traffy_public_bucket|cdn\.traffy\.in\.th)/[a-zA-Z0-9._/\-%]+$#', $u)) {
        return $u;
    }
    return '';
}

/**
 * Resolve requested Traffy timeline analysis date window (`period`, `start_date`, `end_date`).
 * Defaults to the project target fiscal window (`TRAFFY_SCOPE_START` .. `TRAFFY_SCOPE_END`).
 */
function public_resolve_traffy_date_window(?array $query = null): array {
    $q = $query ?? $_GET;
    $period    = strtolower(trim((string)($q['period'] ?? '')));
    $startDate = trim((string)($q['start_date'] ?? ($q['startDate'] ?? '')));
    $endDate   = trim((string)($q['end_date'] ?? ($q['endDate'] ?? '')));

    $hasValidStart = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate);
    $hasValidEnd   = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate);

    if ($hasValidStart || $hasValidEnd) {
        $sTs = $hasValidStart ? (strtotime($startDate . ' 00:00:00') ?: null) : null;
        $eTs = $hasValidEnd   ? (strtotime($endDate . ' 23:59:59') ?: null) : null;
        return [
            'period'    => 'custom',
            'startTs'   => $sTs,
            'endTs'     => $eTs,
            'startDate' => $hasValidStart ? $startDate : null,
            'endDate'   => $hasValidEnd ? $endDate : null,
            'label'     => ($hasValidStart ? $startDate : 'เริ่มต้น') . ' ถึง ' . ($hasValidEnd ? $endDate : 'ปัจจุบัน'),
        ];
    }

    if ($period === 'all') {
        return [
            'period'    => 'all',
            'startTs'   => null,
            'endTs'     => null,
            'startDate' => null,
            'endDate'   => null,
            'label'     => 'ข้อมูลสะสมทั้งหมด (อบจ.ลำปาง)',
        ];
    }

    if ($period === '30d') {
        $now = time();
        $sTs = strtotime(date('Y-m-d 00:00:00', $now - 29 * 86400));
        return [
            'period'    => '30d',
            'startTs'   => $sTs,
            'endTs'     => $now,
            'startDate' => date('Y-m-d', $sTs),
            'endDate'   => date('Y-m-d', $now),
            'label'     => '30 วันล่าสุด',
        ];
    }

    if ($period === '90d') {
        $now = time();
        $sTs = strtotime(date('Y-m-d 00:00:00', $now - 89 * 86400));
        return [
            'period'    => '90d',
            'startTs'   => $sTs,
            'endTs'     => $now,
            'startDate' => date('Y-m-d', $sTs),
            'endDate'   => date('Y-m-d', $now),
            'label'     => '90 วันล่าสุด',
        ];
    }

    if ($period === 'y2569') {
        $sTs = strtotime('2026-01-01 00:00:00');
        $eTs = strtotime('2026-12-31 23:59:59');
        return [
            'period'    => 'y2569',
            'startTs'   => $sTs,
            'endTs'     => $eTs,
            'startDate' => '2026-01-01',
            'endDate'   => '2026-12-31',
            'label'     => 'ปี 2569',
        ];
    }

    if ($period === 'y2568') {
        $sTs = strtotime('2025-01-01 00:00:00');
        $eTs = strtotime('2025-12-31 23:59:59');
        return [
            'period'    => 'y2568',
            'startTs'   => $sTs,
            'endTs'     => $eTs,
            'startDate' => '2025-01-01',
            'endDate'   => '2025-12-31',
            'label'     => 'ปี 2568',
        ];
    }

    if ($period === 'fy2569') {
        $sTs = strtotime('2025-10-01 00:00:00');
        $eTs = strtotime('2026-09-30 23:59:59');
        return [
            'period'    => 'fy2569',
            'startTs'   => $sTs,
            'endTs'     => $eTs,
            'startDate' => '2025-10-01',
            'endDate'   => '2026-09-30',
            'label'     => '1 ต.ค. 2568 – 30 ก.ย. 2569',
        ];
    }

    $sTs = strtotime(TRAFFY_SCOPE_START);
    $eTs = strtotime(TRAFFY_SCOPE_END);
    return [
        'period'    => 'current',
        'startTs'   => $sTs,
        'endTs'     => $eTs,
        'startDate' => substr(TRAFFY_SCOPE_START, 0, 10),
        'endDate'   => substr(TRAFFY_SCOPE_END, 0, 10),
        'label'     => '1 ก.ย. 2569 – 30 ก.ย. 2570',
    ];
}

function public_sanitize_complaint(array $r, bool $canViewAllTraffy = false): array {
    $stars = $r['satisfaction_stars'] ?? null;
    $starsNum = is_numeric($stars) ? (float)$stars : null;
    if ($starsNum === null && is_string($stars) && preg_match('/(\d+(?:\.\d+)?)/', $stars, $sm)) {
        $v = (float)$sm[1];
        if ($v > 0) $starsNum = $v;
    }

    $lat = (isset($r['latitude']) && is_numeric($r['latitude'])) ? (float)$r['latitude'] : null;
    $lng = (isset($r['longitude']) && is_numeric($r['longitude'])) ? (float)$r['longitude'] : null;
    if ($lat !== null && $lng !== null && !$canViewAllTraffy) {
        // PDPA / Zero-PII neighborhood rounding (~110m) for public completed-only view
        $lat = round($lat, 3);
        $lng = round($lng, 3);
    }

    $amphoe = trim((string)($r['amphoe'] ?? ''));
    if ($amphoe === '' && function_exists('extract_lampang_amphoe_from_text')) {
        $amphoe = extract_lampang_amphoe_from_text((string)($r['location'] ?? ''));
    }
    $tambon = trim((string)($r['tambon'] ?? ''));
    if ($tambon === '' && function_exists('extract_lampang_tambon_from_text')) {
        $tambon = extract_lampang_tambon_from_text((string)($r['location'] ?? ''));
    }

    $tid = (string)($r['ticket_id'] ?? '');
    $beforePhoto = public_safe_photo_url((string)($r['before_photo_url'] ?? ($r['photo_url'] ?? '')));
    $afterPhoto  = public_safe_photo_url((string)($r['after_photo_url'] ?? ''));
    if ($afterPhoto === $beforePhoto) {
        $afterPhoto = '';
    }

    return [
        'ticket_id'                => $tid,
        'state_name'               => (string)($r['state_name'] ?? 'รับเรื่อง'),
        'agency_status'            => (string)($r['agency_status'] ?? 'งานที่ อบจ.รับเรื่องดำเนินการ'),
        'accepted_by'              => 'อบจ.ลำปาง',
        'problem_type'             => (string)($r['problem_type'] ?? 'ทั่วไป'),
        'summary'                  => public_scrub_text((string)($r['description'] ?? ''), 180),
        'area'                     => public_scrub_text((string)($r['location'] ?? ''), 120),
        'amphoe'                   => $amphoe !== '' ? $amphoe : null,
        'tambon'                   => $tambon !== '' ? $tambon : null,
        'latitude'                 => $lat,
        'longitude'                => $lng,
        'coord_precision'          => ($lat !== null && $lng !== null) ? ($canViewAllTraffy ? 'exact' : 'neighborhood') : null,
        'org_name'                 => 'อบจ.ลำปาง',
        'photo_url'                => public_safe_photo_url((string)($r['photo_url'] ?? '')),
        'before_photo_url'         => $beforePhoto !== '' ? $beforePhoto : null,
        'after_photo_url'          => $afterPhoto !== '' ? $afterPhoto : null,
        'ticket_datetime'          => (string)($r['reported_at_iso'] ?? ($r['ticket_datetime'] ?? '')),
        'reported_thai_dt'         => $r['reported_thai_dt'] ?? null,
        'accepted_at'              => $r['pao_accepted_at'] ?? null,
        'accepted_thai_dt'         => $r['pao_accepted_thai_dt'] ?? null,
        'completed_at'             => $r['pao_completed_at'] ?? null,
        'completed_thai_dt'        => $r['pao_completed_thai_dt'] ?? null,
        'latest_event_title'       => $r['latest_event_title'] ?? null,
        'latest_event_thai_dt'     => $r['latest_event_thai_dt'] ?? null,
        'latest_event_actor'       => $r['latest_event_actor'] ?? null,
        'latest_event_note'        => !empty($r['latest_event_note']) ? public_scrub_text((string)$r['latest_event_note'], 180) : null,
        'response_seconds'         => isset($r['response_seconds']) ? (int)$r['response_seconds'] : null,
        'response_duration_text'   => $r['response_duration_text'] ?? null,
        'resolution_seconds'       => isset($r['resolution_seconds']) ? (int)$r['resolution_seconds'] : null,
        'resolution_duration_text' => $r['resolution_duration_text'] ?? null,
        'follow_up_count'          => (int)($r['follow_up_count'] ?? 0),
        'needs_urgent_followup'    => !empty($r['needs_urgent_followup']),
        'satisfaction_stars'       => $starsNum,
        'traffy_web_url'           => ($canViewAllTraffy && $tid !== '') ? ('https://fondue.traffy.in.th/detail?ticket_id=' . rawurlencode($tid)) : null,
        'recorded_at'              => (string)($r['recorded_at'] ?? ''),
    ];
}

/**
 * Build a strictly Zero-PII public timeline for a single verified Lampang PAO complaint case.
 * Only serves cases that have been verified as accepted ("รับเรื่อง") by "อบจ.ลำปาง".
 * Unauthenticated citizens can inspect ONLY completed ("เสร็จสิ้น") cases; in-progress cases require Staff/Executive session.
 */
function public_build_case_timeline(?PDO $pdo, string $ticketId, bool $canViewAllTraffy = false): ?array {
    $cleanId = trim($ticketId);
    if ($cleanId === '' || !preg_match('/^[A-Za-z0-9\-_]{3,50}$/', $cleanId) || stripos($cleanId, 'TEST') !== false) {
        return null;
    }

    $caseRow = null;
    if ($pdo !== null) {
        $stmt = $pdo->prepare("
            SELECT ticket_id, state_name, agency_status, problem_type, description, location,
                   latitude, longitude, amphoe, tambon,
                   org_name, photo_url, ticket_datetime, satisfaction_stars, raw_timeline, recorded_at, created_at
            FROM tbl_complaints_monitoring
            WHERE ticket_id = ?
            LIMIT 1
        ");
        $stmt->execute([$cleanId]);
        $caseRow = $stmt->fetch() ?: null;
    } else {
        $snap = get_latest_cloud_snapshot_bundle();
        foreach (($snap['complaints'] ?? []) as $c) {
            if (($c['ticket_id'] ?? '') === $cleanId && !empty($c['pao_verified'])) {
                $caseRow = $c;
                break;
            }
        }
    }

    if ($caseRow === null) {
        return null;
    }

    $filtered = filter_pao_verified_complaints([$caseRow], null, null);
    if (empty($filtered['matched'])) {
        return null;
    }

    $verifiedRow = $filtered['matched'][0];
    $tl = $verifiedRow['_tl_analysis'] ?? null;
    $sanitizedCase = public_sanitize_complaint($verifiedRow, $canViewAllTraffy);

    $isCaseFinished = (mb_strpos((string)$sanitizedCase['state_name'], 'เสร็จสิ้น') !== false);
    if (!$isCaseFinished && !$canViewAllTraffy) {
        return [
            'forbidden' => true,
            'error'     => 'ข้อมูลเรื่องร้องเรียนที่อยู่ระหว่างดำเนินการเป็นข้อมูลปิด สงวนสิทธิ์เฉพาะเจ้าหน้าที่และผู้บริหาร อบจ.ลำปาง กรุณาเข้าสู่ระบบ',
        ];
    }

    $publicTimeline = [];
    if ($tl !== null && !empty($tl['events'])) {
        $rawEvs = $tl['events'];
        $mergedEvs = [];
        foreach ($rawEvs as $ev) {
            $safePhoto = public_safe_photo_url((string)($ev['photoUrl'] ?? ''));
            // Collapse consecutive empty-note attachment sub-events on initial report into attachments[]
            $lastIdx = count($mergedEvs) - 1;
            if (
                $lastIdx >= 0
                && $ev['state'] === 'รอรับเรื่อง'
                && $mergedEvs[$lastIdx]['state'] === 'รอรับเรื่อง'
                && trim((string)$ev['note']) === ''
                && $ev['isReporter']
            ) {
                if ($safePhoto !== '') {
                    $mergedEvs[$lastIdx]['attachments'][] = $safePhoto;
                }
                continue;
            }
            $ev['safePhoto'] = $safePhoto;
            $ev['attachments'] = $safePhoto !== '' ? [$safePhoto] : [];
            $mergedEvs[] = $ev;
        }

        $totalEv = count($mergedEvs);
        $curState = $sanitizedCase['state_name'];
        $isFinished = (mb_strpos($curState, 'เสร็จสิ้น') !== false);
        $isCancelled = (mb_strpos($curState, 'ยกเลิก') !== false || mb_strpos($curState, 'ไม่เกี่ยวข้อง') !== false);

        foreach ($mergedEvs as $idx => $ev) {
            $isLast = ($idx === $totalEv - 1);
            $kind = 'done';
            if ($ev['pillTone'] === 'cancelled') {
                $kind = 'cancelled';
            } elseif ($ev['pillTone'] === 'followup') {
                $kind = 'followup';
            } elseif ($isLast && !$isFinished && !$isCancelled) {
                $kind = 'active';
            }

            $descText = public_scrub_text((string)($ev['note'] ?? ''), 280);
            if ($descText === '') {
                if ($ev['state'] === 'รับเรื่อง' && $ev['isPaoActor']) {
                    $descText = 'อบจ.ลำปาง รับเรื่องและอยู่ระหว่างดำเนินการตรวจสอบแก้ไขปัญหา';
                } elseif ($ev['state'] === 'รอรับเรื่อง') {
                    $descText = 'ประชาชนแจ้งเรื่องร้องเรียนเข้าสู่ระบบ Traffy Fondue';
                } elseif ($ev['pillTone'] === 'followup') {
                    $descText = 'ผู้แจ้งติดตามความคืบหน้าของการดำเนินงาน';
                } elseif ($ev['pillTone'] === 'completed') {
                    $descText = 'ดำเนินการแก้ไขปัญหาเสร็จสิ้นเรียบร้อยแล้ว';
                } else {
                    $descText = 'บันทึกความคืบหน้าการดำเนินงานในระบบ';
                }
            }

            $publicTimeline[] = [
                'timestamp'             => (string)$ev['timestamp'],
                'thaiDt'                => (string)$ev['thaiDt'],
                'eventType'             => (string)$ev['pillTone'],
                'pillTone'              => (string)$ev['pillTone'],
                'title'                 => public_scrub_text((string)$ev['state'], 80) ?: 'อัปเดตสถานะ',
                'actorHeadline'         => public_scrub_text((string)$ev['actorHeadline'], 120),
                'actorFooter'           => public_scrub_text((string)$ev['actorFooterPublic'], 120),
                'isPaoActor'            => !empty($ev['isPaoActor']),
                'description'           => $descText,
                'agency'                => $ev['isPaoActor'] ? 'อบจ.ลำปาง' : public_scrub_text((string)$ev['agencyName'], 120),
                'photoUrl'              => $ev['safePhoto'],
                'attachments'           => $ev['attachments'],
                'elapsedFromReportText' => $ev['elapsedFromReportText'],
                'elapsedFromPrevText'   => $ev['elapsedFromPrevText'],
                'statusKind'            => $kind,
            ];
        }
    } elseif (!empty($sanitizedCase['accepted_at'])) {
        // Cloud fallback emergency timeline when raw_timeline is omitted
        if ($sanitizedCase['ticket_datetime'] !== '') {
            $publicTimeline[] = [
                'timestamp'             => $sanitizedCase['ticket_datetime'],
                'thaiDt'                => $sanitizedCase['reported_thai_dt'] ?? $sanitizedCase['ticket_datetime'],
                'eventType'             => 'reported',
                'pillTone'              => 'reported',
                'title'                 => 'รอรับเรื่อง',
                'actorHeadline'         => '',
                'actorFooter'           => 'โดย ผู้แจ้ง',
                'isPaoActor'            => false,
                'description'           => $sanitizedCase['summary'] ?: 'แจ้งเรื่องร้องเรียนเข้าสู่ระบบ',
                'agency'                => '',
                'photoUrl'              => $sanitizedCase['photo_url'],
                'attachments'           => $sanitizedCase['photo_url'] !== '' ? [$sanitizedCase['photo_url']] : [],
                'elapsedFromReportText' => null,
                'elapsedFromPrevText'   => null,
                'statusKind'            => 'done',
            ];
        }
        $publicTimeline[] = [
            'timestamp'             => $sanitizedCase['accepted_at'],
            'thaiDt'                => $sanitizedCase['accepted_thai_dt'] ?? $sanitizedCase['accepted_at'],
            'eventType'             => 'accepted',
            'pillTone'              => 'accepted',
            'title'                 => 'รับเรื่อง',
            'actorHeadline'         => 'โดย อบจ.ลำปาง',
            'actorFooter'           => 'โดย เจ้าหน้าที่ (อบจ.ลำปาง)',
            'isPaoActor'            => true,
            'description'           => 'อบจ.ลำปาง รับเรื่องและอยู่ระหว่างดำเนินการ',
            'agency'                => 'อบจ.ลำปาง',
            'photoUrl'              => '',
            'attachments'           => [],
            'elapsedFromReportText' => $sanitizedCase['response_duration_text'] ? ('หลังแจ้ง ' . $sanitizedCase['response_duration_text']) : null,
            'elapsedFromPrevText'   => null,
            'statusKind'            => mb_strpos($sanitizedCase['state_name'], 'เสร็จสิ้น') !== false ? 'done' : 'active',
        ];
    }

    $curState = $sanitizedCase['state_name'];
    $isFinished = (mb_strpos($curState, 'เสร็จสิ้น') !== false);
    $isCancelled = (mb_strpos($curState, 'ยกเลิก') !== false || mb_strpos($curState, 'ไม่เกี่ยวข้อง') !== false);

    $expectedNextSteps = [];
    if (!$isFinished && !$isCancelled) {
        if (mb_strpos($curState, 'รับเรื่อง') !== false) {
            $expectedNextSteps[] = ['title' => 'ลงพื้นที่และดำเนินการแก้ไขโดย อบจ.ลำปาง', 'description' => 'เจ้าหน้าที่ อบจ.ลำปาง ดำเนินการแก้ไขและอัปเดตผลการปฏิบัติงาน'];
            $expectedNextSteps[] = ['title' => 'ดำเนินการเสร็จสิ้น', 'description' => 'บันทึกผลการแก้ไขปัญหาพร้อมภาพถ่ายหลังดำเนินการ'];
        } else {
            $expectedNextSteps[] = ['title' => 'ดำเนินการเสร็จสิ้น', 'description' => 'รอการยืนยันผลการแก้ไขปัญหาจาก อบจ.ลำปาง'];
        }
    }

    return [
        'case'              => $sanitizedCase,
        'public_timeline'   => $publicTimeline,
        'expectedNextSteps' => $expectedNextSteps,
        'historyCount'      => count($publicTimeline),
    ];
}

function public_api_keys_file(): string {
    return LP_PAO_RUNTIME_DIR . DIRECTORY_SEPARATOR . 'agency_api_keys.json';
}

function public_list_api_keys(): array {
    $items = read_json_file(public_api_keys_file(), []);
    if (!is_array($items)) return [];
    $out = [];
    foreach ($items as $k) {
        if (!is_array($k)) continue;
        $out[] = [
            'id'           => (string)($k['id'] ?? ''),
            'agencyName'   => (string)($k['agencyName'] ?? ''),
            'keyPrefix'    => (string)($k['keyPrefix'] ?? 'ws2_ag_***'),
            'scopes'       => $k['scopes'] ?? ['overview', 'environment', 'traffy'],
            'rateLimit'    => (int)($k['rateLimit'] ?? 600),
            'active'       => !empty($k['active']),
            'createdAt'    => $k['createdAt'] ?? null,
            'lastUsedAt'   => $k['lastUsedAt'] ?? null,
            'revokedAt'    => $k['revokedAt'] ?? null,
        ];
    }
    return $out;
}

function public_create_api_key(string $agencyName, array $scopes = ['overview', 'environment', 'traffy'], int $rateLimit = 600): array {
    $agencyClean = public_scrub_text($agencyName, 80);
    if ($agencyClean === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อหน่วยงาน');
    }
    $validScopes = ['overview', 'environment', 'traffy'];
    $cleanScopes = array_values(array_intersect($validScopes, array_map('strval', $scopes)));
    if (empty($cleanScopes)) $cleanScopes = $validScopes;

    $rawKey = 'ws2_ag_' . bin2hex(random_bytes(18));
    $keyHash = hash('sha256', $rawKey);
    $keyId = 'ag-' . substr(bin2hex(random_bytes(6)), 0, 12);
    $nowStr = date('Y-m-d H:i:s');

    $record = [
        'id'         => $keyId,
        'agencyName' => $agencyClean,
        'keyPrefix'  => substr($rawKey, 0, 13) . '...',
        'keyHash'    => $keyHash,
        'scopes'     => $cleanScopes,
        'rateLimit'  => max(60, min(3000, $rateLimit)),
        'active'     => true,
        'createdAt'  => $nowStr,
        'lastUsedAt' => null,
        'revokedAt'  => null,
    ];

    update_json_file_atomic(public_api_keys_file(), [], function (array $list) use ($record) {
        $list[] = $record;
        return $list;
    });

    sys_log_record([
        'module'         => 'public_api',
        'action'         => 'Issue Inter-Agency API Key',
        'status'         => 'success',
        'trigger_source' => 'user',
        'summary'        => "ออก API Key ให้หน่วยงาน [{$agencyClean}] (ID: {$keyId})",
    ]);

    return [
        'id'         => $keyId,
        'agencyName' => $agencyClean,
        'apiKey'     => $rawKey, // Shown ONLY once upon issuance!
        'keyPrefix'  => $record['keyPrefix'],
        'scopes'     => $cleanScopes,
        'rateLimit'  => $record['rateLimit'],
        'createdAt'  => $nowStr,
    ];
}

function public_revoke_api_key(string $keyId): bool {
    $revokedName = '';
    $found = false;
    update_json_file_atomic(public_api_keys_file(), [], function (array $list) use ($keyId, &$found, &$revokedName) {
        foreach ($list as &$item) {
            if (($item['id'] ?? '') === $keyId && !empty($item['active'])) {
                $item['active'] = false;
                $item['revokedAt'] = date('Y-m-d H:i:s');
                $revokedName = (string)($item['agencyName'] ?? $keyId);
                $found = true;
            }
        }
        return $list;
    });
    if ($found) {
        sys_log_record([
            'module'         => 'public_api',
            'action'         => 'Revoke Inter-Agency API Key',
            'status'         => 'success',
            'trigger_source' => 'user',
            'summary'        => "เพิกถอน API Key ของหน่วยงาน [{$revokedName}] ({$keyId})",
        ]);
    }
    return $found;
}

function public_extract_provided_api_key(): string {
    $hdr = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($hdr !== '') return $hdr;
    $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (stripos($auth, 'Bearer ') === 0) {
        $tok = trim(substr($auth, 7));
        if (strpos($tok, 'ws2_ag_') === 0) return $tok;
    }
    return trim((string)($_GET['api_key'] ?? ''));
}

/**
 * Returns: null (no key provided), false (invalid/revoked), or array (valid agency record)
 */
function public_verify_api_key_if_present() {
    $raw = public_extract_provided_api_key();
    if ($raw === '') return null;
    $hash = hash('sha256', $raw);
    $matched = false;

    update_json_file_atomic(public_api_keys_file(), [], function (array $list) use ($hash, &$matched) {
        foreach ($list as &$item) {
            if (!empty($item['active']) && !empty($item['keyHash']) && hash_equals((string)$item['keyHash'], $hash)) {
                $item['lastUsedAt'] = date('Y-m-d H:i:s');
                $matched = $item;
                break;
            }
        }
        return $list;
    });

    if (is_array($matched)) {
        unset($matched['keyHash']);
    }
    return $matched;
}

/**
 * Sliding-window 60-second rate limiter stored atomically in runtime/.
 */
function public_rate_limit_check(string $bucketKey, int $limitPerMin): array {
    $rlFile = LP_PAO_RUNTIME_DIR . DIRECTORY_SEPARATOR . 'public_rate_limits.json';
    $res = security_sliding_window_hit($rlFile, $bucketKey, $limitPerMin, 60, true);

    if (!headers_sent()) {
        header("X-RateLimit-Limit: {$res['limit']}");
        header("X-RateLimit-Remaining: {$res['remaining']}");
        header('X-RateLimit-Window: 60');
    }

    return ['allowed' => $res['allowed'], 'limit' => $res['limit'], 'remaining' => $res['remaining']];
}

/**
 * Database-Only Geo-Lookup for STRICTLY Verified Lampang PAO ("โดย อบจ.ลำปาง") Traffy Fondue cases
 * stored in MySQL `tbl_complaints_monitoring` across all 13 Amphoes of Lampang.
 * NEVER includes other agencies (เทศบาล/อบต./จังหวัด) or test tickets, and NEVER calls external APIs.
 */
function public_build_traffy_nearby(?PDO $pdo, array $q, bool $canViewAllTraffy = false): array {
    $lat = parse_float_or_null($q['lat'] ?? null);
    $lng = parse_float_or_null($q['lng'] ?? null);
    $hasCoords = ($lat !== null && $lng !== null && $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180);

    $inLampang = true;
    $detectedAmphoe = null;
    if ($hasCoords) {
        $geoAmp = resolve_lampang_amphoe_from_coords($lat, $lng);
        if ($geoAmp !== null) {
            $detectedAmphoe = $geoAmp['amphoe'];
        } else {
            $inLampang = false;
        }
    }

    $requestedAmphoe = trim((string)($q['amphoe'] ?? ''));
    if ($requestedAmphoe === 'all') $requestedAmphoe = '';
    if ($requestedAmphoe !== '') {
        $resolvedReq = extract_lampang_amphoe_from_text($requestedAmphoe);
        $requestedAmphoe = $resolvedReq !== '' ? $resolvedReq : $requestedAmphoe;
    }
    $activeAmphoe = $requestedAmphoe !== '' ? $requestedAmphoe : ($detectedAmphoe ?? '');

    $radiusRaw = strtolower(trim((string)($q['radius_km'] ?? ($hasCoords ? 'all' : 'all'))));
    $useRadius = ($hasCoords && $inLampang && $radiusRaw !== 'all' && is_numeric($radiusRaw) && (float)$radiusRaw > 0);
    $radiusKm = $useRadius ? min(max((float)$radiusRaw, 0.5), 50.0) : null;

    $statusParam = strtolower(trim((string)($q['status'] ?? 'all')));
    if (!$canViewAllTraffy) {
        $statusParam = 'done';
    } elseif (!in_array($statusParam, ['all', 'done', 'active'], true)) {
        $statusParam = 'all';
    }
    $limit = min(max((int)($q['limit'] ?? 40), 1), 100);

    if ($pdo === null) {
        return [
            'available' => false,
            'source' => 'unavailable',
            'query' => ['lat' => $lat, 'lng' => $lng, 'amphoe' => $activeAmphoe, 'radiusKm' => $radiusKm, 'inLampang' => $inLampang],
            'summary' => ['completedCount' => 0, 'inProgressCount' => $canViewAllTraffy ? 0 : null, 'total' => 0, 'topCategoriesDone' => [], 'topCategoriesActive' => []],
            'amphoeSummary' => null,
            'items' => [],
        ];
    }

    // Load strictly verified Lampang PAO ("โดย อบจ.ลำปาง") rows from MySQL
    $rawRows = $pdo->query("
        SELECT ticket_id, state_name, agency_status, problem_type, description, location,
               latitude, longitude, amphoe, tambon, org_name, photo_url, ticket_datetime,
               satisfaction_stars, raw_timeline, recorded_at
        FROM tbl_complaints_monitoring
        WHERE ticket_id NOT LIKE '%TEST%'
          AND raw_timeline IS NOT NULL
          AND (agency_status LIKE 'งานที่ อบจ.%' OR raw_timeline LIKE '%19022%' OR raw_timeline LIKE '%อบจ.ลำปาง%')
        ORDER BY recorded_at DESC, id DESC
    ")->fetchAll();

    $verifiedPaoRows = filter_pao_verified_complaints($rawRows, null, null)['matched'];

    // Filter out any test descriptions & compute exact Haversine distance + Amphoe totals
    $matchedAll = [];
    $completedCnt = 0;
    $activeCnt = 0;
    $ampDoneCnt = 0;
    $ampActiveCnt = 0;
    $catDone = [];
    $catActive = [];
    $tambonDone = [];
    $latestSync = null;

    foreach ($verifiedPaoRows as $vr) {
        $descStr = (string)($vr['description'] ?? '');
        if (mb_strpos($descStr, 'ทดสอบ') !== false || stripos($descStr, 'test') !== false) {
            continue;
        }
        $clean = public_sanitize_complaint($vr, $canViewAllTraffy);
        $isDone = (mb_strpos((string)$clean['state_name'], 'เสร็จสิ้น') !== false);
        if (!$canViewAllTraffy && !$isDone) {
            continue;
        }
        if ($latestSync === null || strcmp((string)$clean['recorded_at'], (string)$latestSync) > 0) {
            $latestSync = $clean['recorded_at'];
        }

        $rowAmp = trim((string)($clean['amphoe'] ?? ''));
        if ($rowAmp === '') {
            $rowAmp = extract_lampang_amphoe_from_text((string)($clean['area'] ?? ''));
        }

        // Amphoe-wide PAO totals
        if ($activeAmphoe !== '' && $rowAmp === $activeAmphoe) {
            if ($isDone) $ampDoneCnt++;
            else $ampActiveCnt++;
        }

        $rLat = parse_float_or_null($vr['latitude'] ?? null);
        $rLng = parse_float_or_null($vr['longitude'] ?? null);
        $distKm = null;
        if ($hasCoords && $rLat !== null && $rLng !== null) {
            $dLat = deg2rad($rLat - $lat);
            $dLng = deg2rad($rLng - $lng);
            $a = sin($dLat / 2) * sin($dLat / 2)
               + cos(deg2rad($lat)) * cos(deg2rad($rLat)) * sin($dLng / 2) * sin($dLng / 2);
            $distKm = 6371.0 * 2.0 * atan2(sqrt($a), sqrt(1.0 - $a));
        }

        // Scope match: either within GPS radius OR inside selected Amphoe (strictly 13 Amphoes of Lampang)
        if ($useRadius) {
            if ($distKm === null || $distKm > $radiusKm) {
                continue;
            }
        } elseif ($activeAmphoe !== '') {
            if ($rowAmp !== $activeAmphoe) {
                continue;
            }
        }

        $pType = trim((string)($clean['problem_type'] ?: 'ทั่วไป')) ?: 'ทั่วไป';
        $tb = trim((string)($clean['tambon'] ?? ''));

        if ($isDone) {
            $completedCnt++;
            $catDone[$pType] = ($catDone[$pType] ?? 0) + 1;
            if ($tb !== '') $tambonDone[$tb] = ($tambonDone[$tb] ?? 0) + 1;
        } else {
            $activeCnt++;
            $catActive[$pType] = ($catActive[$pType] ?? 0) + 1;
        }

        if ($statusParam === 'done' && !$isDone) continue;
        if ($statusParam === 'active' && $isDone) continue;

        $matchedAll[] = [
            'clean'     => $clean,
            'is_done'   => $isDone,
            'dist_km'   => $distKm,
            'amphoe'    => $rowAmp,
        ];
    }

    arsort($catDone);
    arsort($catActive);
    arsort($tambonDone);

    usort($matchedAll, function (array $a, array $b) use ($hasCoords): int {
        if ($hasCoords) {
            $da = $a['dist_km'] ?? INF;
            $db = $b['dist_km'] ?? INF;
            if (abs($da - $db) > 0.001) return ($da < $db) ? -1 : 1;
        }
        $ta = (string)($a['clean']['completed_at'] ?: $a['clean']['accepted_at'] ?: $a['clean']['ticket_datetime'] ?: '');
        $tb = (string)($b['clean']['completed_at'] ?: $b['clean']['accepted_at'] ?: $b['clean']['ticket_datetime'] ?: '');
        return strcmp($tb, $ta);
    });

    $items = [];
    foreach (array_slice($matchedAll, 0, $limit) as $entry) {
        $c = $entry['clean'];
        $items[] = [
            'ticket_id'         => (string)$c['ticket_id'],
            'state_name'        => (string)$c['state_name'],
            'is_completed'      => $entry['is_done'],
            'problem_type'      => (string)($c['problem_type'] ?: 'ทั่วไป'),
            'summary'           => (string)$c['summary'],
            'area'              => (string)$c['area'],
            'amphoe'            => (string)$entry['amphoe'],
            'tambon'            => (string)($c['tambon'] ?? ''),
            'org_name'          => 'อบจ.ลำปาง',
            'photo_url'         => (string)($c['photo_url'] ?? ''),
            'reported_at'       => $c['ticket_datetime'] ?? null,
            'reported_thai_dt'  => $c['reported_thai_dt'] ?? null,
            'finished_at'       => $c['completed_at'] ?? null,
            'finished_thai_dt'  => $c['completed_thai_dt'] ?? null,
            'last_activity_dt'  => $c['latest_event_thai_dt'] ?? ($c['accepted_thai_dt'] ?? null),
            'distance_km'       => $entry['dist_km'] !== null ? round((float)$entry['dist_km'], 1) : null,
            'latitude'          => $c['latitude'],
            'longitude'         => $c['longitude'],
            'coord_precision'   => $c['coord_precision'],
            'traffy_web_url'    => $c['traffy_web_url'],
        ];
    }

    $amphoeSummary = null;
    if ($activeAmphoe !== '') {
        $amphoeSummary = [
            'amphoe'          => $activeAmphoe,
            'completedCount'  => $ampDoneCnt,
            'inProgressCount' => $canViewAllTraffy ? $ampActiveCnt : null,
            'total'           => $canViewAllTraffy ? ($ampDoneCnt + $ampActiveCnt) : $ampDoneCnt,
        ];
    }

    $formatTop = function (array $map, int $max = 5): array {
        $out = [];
        foreach (array_slice($map, 0, $max, true) as $k => $v) {
            $out[] = ['label' => $k, 'count' => $v];
        }
        return $out;
    };

    return [
        'available' => true,
        'source'    => 'live_mysql_pao_verified',
        'query'     => [
            'hasCoords'      => $hasCoords,
            'inLampang'      => $inLampang,
            'detectedAmphoe' => $detectedAmphoe,
            'activeAmphoe'   => $activeAmphoe !== '' ? $activeAmphoe : null,
            'radiusKm'       => $radiusKm,
            'status'         => $statusParam,
            'scopeAgency'    => 'อบจ.ลำปาง',
            'accessMode'     => $canViewAllTraffy ? 'staff_full' : 'public_completed_only',
        ],
        'summary' => [
            'total'               => $canViewAllTraffy ? ($completedCnt + $activeCnt) : $completedCnt,
            'completedCount'      => $completedCnt,
            'inProgressCount'     => $canViewAllTraffy ? $activeCnt : null,
            'completionRatePct'   => ($canViewAllTraffy && ($completedCnt + $activeCnt) > 0)
                ? round(($completedCnt / ($completedCnt + $activeCnt)) * 100, 1)
                : ($completedCnt > 0 ? 100.0 : 0.0),
            'topCategoriesDone'   => $formatTop($catDone, 5),
            'topCategoriesActive' => $canViewAllTraffy ? $formatTop($catActive, 5) : [],
            'topTambonsDone'      => $formatTop($tambonDone, 5),
            'paoVerifiedTotal'    => count($verifiedPaoRows),
            'lastSyncedAt'        => $latestSync,
        ],
        'amphoeSummary' => $amphoeSummary,
        'items'         => $items,
    ];
}

function public_load_data_sources(?PDO $pdo): array {
    if ($pdo !== null) {
        $water = $pdo->query("
            SELECT w.station_name, w.river, w.amphoe, w.current_water_level_m,
                   w.left_bank_level_m, w.bank_difference_m, w.trend, w.status,
                   w.current_rain_mm, w.forecast_rain_24h_mm, w.risk_level, w.recorded_at
            FROM tbl_water_disaster_monitoring w
            INNER JOIN (SELECT station_name, MAX(id) AS max_id FROM tbl_water_disaster_monitoring WHERE station_name NOT LIKE '%Test%' GROUP BY station_name) latest
              ON w.id = latest.max_id
            ORDER BY w.station_name ASC
        ")->fetchAll();

        $rain = $pdo->query("
            SELECT r.station_name, r.location, r.river_basin, r.rain_mm, r.rain_status, r.measured_time, r.recorded_at
            FROM tbl_rainfall_monitoring r
            INNER JOIN (SELECT station_name, MAX(id) AS max_id FROM tbl_rainfall_monitoring WHERE station_name NOT LIKE '%Test%' GROUP BY station_name) latest
              ON r.id = latest.max_id
            ORDER BY r.rain_mm DESC, r.station_name ASC
        ")->fetchAll();

        $drought = $pdo->query("
            SELECT d.dam_name, d.dam_type, d.capacity_m_cum, d.water_volume_m_cum,
                   d.water_percent, d.usable_water_m_cum, d.inflow_m_cum, d.discharge_m_cum, d.recorded_at
            FROM tbl_drought_monitoring d
            INNER JOIN (SELECT dam_name, MAX(id) AS max_id FROM tbl_drought_monitoring WHERE dam_name NOT LIKE '%Test%' GROUP BY dam_name) latest
              ON d.id = latest.max_id
            ORDER BY d.capacity_m_cum DESC
        ")->fetchAll();

        $pm25 = $pdo->query("
            SELECT p.station_name, p.tambon, p.amphoe, p.pm25_value, p.pm25_avg_24h,
                   p.air_quality_status, p.time_label, p.recorded_at
            FROM tbl_pm25_monitoring p
            INNER JOIN (SELECT station_name, MAX(id) AS max_id FROM tbl_pm25_monitoring WHERE station_name NOT LIKE '%Test%' GROUP BY station_name) latest
              ON p.id = latest.max_id
            ORDER BY p.pm25_value DESC
        ")->fetchAll();

        $complaints = $pdo->query("
            SELECT ticket_id, state_name, agency_status, problem_type, description, location, latitude, longitude, amphoe, tambon, org_name, photo_url, ticket_datetime, satisfaction_stars, raw_timeline, recorded_at
            FROM tbl_complaints_monitoring
            WHERE ticket_id NOT LIKE '%TEST%'
              AND raw_timeline IS NOT NULL
              AND (agency_status LIKE 'งานที่ อบจ.%' OR raw_timeline LIKE '%19022%' OR raw_timeline LIKE '%อบจ.ลำปาง%')
            ORDER BY recorded_at DESC, id DESC
        ")->fetchAll();

        return [
            'source'     => 'live_mysql',
            'water'      => $water,
            'rainfall'   => $rain,
            'drought'    => $drought,
            'pm25'       => $pm25,
            'complaints' => $complaints,
        ];
    }

    // Cloud Snapshot emergency fallback when MySQL is offline
    $snap = get_latest_cloud_snapshot_bundle();
    return [
        'source'     => !empty($snap) ? 'cloud_fallback' : 'unavailable',
        'water'      => $snap['water'] ?? [],
        'rainfall'   => $snap['rainfall'] ?? [],
        'drought'    => $snap['drought'] ?? [],
        'pm25'       => $snap['pm25'] ?? [],
        'complaints' => $snap['complaints'] ?? [],
    ];
}

function public_build_traffy_stats(array $rawComplaints, ?array $window = null, bool $canViewAllTraffy = false): array {
    $win = $window ?? public_resolve_traffy_date_window();
    $filteredRes = filter_pao_verified_complaints($rawComplaints, $win['startTs'], $win['endTs']);
    $verifiedRows = $filteredRes['matched'];

    // Count total completed PAO cases across all stored periods (safe for public completed-only discovery)
    $allPeriodsCompletedTotal = 0;
    if (!$canViewAllTraffy) {
        $allVer = filter_pao_verified_complaints($rawComplaints, null, null)['matched'];
        foreach ($allVer as $ar) {
            if (mb_strpos((string)($ar['state_name'] ?? ''), 'เสร็จสิ้น') !== false) {
                $allPeriodsCompletedTotal++;
            }
        }
        // Strictly filter out non-completed (closed internal) cases for unauthenticated public users!
        $verifiedRows = array_values(array_filter($verifiedRows, function (array $r): bool {
            return mb_strpos((string)($r['state_name'] ?? ''), 'เสร็จสิ้น') !== false;
        }));
    } else {
        $allVer = filter_pao_verified_complaints($rawComplaints, null, null)['matched'];
        foreach ($allVer as $ar) {
            if (mb_strpos((string)($ar['state_name'] ?? ''), 'เสร็จสิ้น') !== false) {
                $allPeriodsCompletedTotal++;
            }
        }
    }

    $byState = [];
    $byAgency = [];
    $byType = [];
    $byAmphoe = [];
    $starsSum = 0.0;
    $starsCnt = 0;
    $completedTotal = 0;
    $inProgressTotal = 0;
    $followUpCasesCount = 0;
    $respSecSum = 0;
    $respSecCnt = 0;
    $resSecSum = 0;
    $resSecCnt = 0;
    $sanitized = [];

    foreach ($verifiedRows as $r) {
        $clean = public_sanitize_complaint($r, $canViewAllTraffy);
        $sanitized[] = $clean;
        $st = $clean['state_name'] ?: 'รับเรื่อง';
        $ag = $clean['agency_status'] ?: 'งานที่ อบจ.รับเรื่องดำเนินการ';
        $tp = $clean['problem_type'] ?: 'ทั่วไป';
        $am = !empty($clean['amphoe']) ? ('อ.' . $clean['amphoe']) : 'ไม่ระบุอำเภอ';

        $byState[$st] = ($byState[$st] ?? 0) + 1;
        $byAgency[$ag] = ($byAgency[$ag] ?? 0) + 1;
        $byType[$tp] = ($byType[$tp] ?? 0) + 1;
        $byAmphoe[$am] = ($byAmphoe[$am] ?? 0) + 1;

        if (mb_strpos($st, 'เสร็จสิ้น') !== false) {
            $completedTotal++;
        } else {
            $inProgressTotal++;
        }
        if ($clean['follow_up_count'] > 0) {
            $followUpCasesCount++;
        }
        if ($clean['response_seconds'] !== null && $clean['response_seconds'] >= 0) {
            $respSecSum += $clean['response_seconds'];
            $respSecCnt++;
        }
        if ($clean['resolution_seconds'] !== null && $clean['resolution_seconds'] >= 0) {
            $resSecSum += $clean['resolution_seconds'];
            $resSecCnt++;
        }
        if ($clean['satisfaction_stars'] !== null && $clean['satisfaction_stars'] > 0) {
            $starsSum += $clean['satisfaction_stars'];
            $starsCnt++;
        }
    }
    arsort($byState);
    arsort($byAgency);
    arsort($byType);
    arsort($byAmphoe);

    $totalCnt = count($sanitized);
    $compPct  = $totalCnt > 0 ? round(($completedTotal / $totalCnt) * 100, 1) : 0.0;
    $avgRespSec = $respSecCnt > 0 ? (int)round($respSecSum / $respSecCnt) : null;
    $avgResSec  = $resSecCnt > 0 ? (int)round($resSecSum / $resSecCnt) : null;

    return [
        'summary' => [
            'accessMode'             => $canViewAllTraffy ? 'staff_full' : 'public_completed_only',
            'isInternalLocked'       => !$canViewAllTraffy,
            'total'                  => $canViewAllTraffy ? $totalCnt : $completedTotal,
            'paoCount'               => $canViewAllTraffy ? $totalCnt : $completedTotal,
            'otherAgencyCount'       => 0,
            'completedCount'         => $completedTotal,
            'inProgressCount'        => $canViewAllTraffy ? $inProgressTotal : null,
            'pendingCount'           => 0,
            'followUpCasesCount'     => $canViewAllTraffy ? $followUpCasesCount : 0,
            'completionRatePct'      => $canViewAllTraffy ? $compPct : ($completedTotal > 0 ? 100.0 : 0.0),
            'avgResponseSeconds'     => $avgRespSec,
            'avgResponseText'        => $avgRespSec !== null ? format_traffy_thai_duration($avgRespSec) : null,
            'avgResolutionSeconds'   => $avgResSec,
            'avgResolutionText'      => $avgResSec !== null ? format_traffy_thai_duration($avgResSec) : null,
            'avgSatisfaction'        => $starsCnt > 0 ? round($starsSum / $starsCnt, 2) : null,
            'ratedCount'             => $starsCnt,
            'latestRecordedAt'       => $sanitized[0]['recorded_at'] ?? null,
            'scopeAgency'            => 'อบจ.ลำปาง',
            'dateWindow'             => [
                'period'                   => $win['period'],
                'startDate'                => $win['startDate'],
                'endDate'                  => $win['endDate'],
                'label'                    => $win['label'],
                'allPeriodsPaoTotal'       => $canViewAllTraffy ? $filteredRes['allPeriodsPaoTotal'] : $allPeriodsCompletedTotal,
                'allPeriodsCompletedTotal' => $allPeriodsCompletedTotal,
            ],
        ],
        'breakdown' => [
            'byState'  => $byState,
            'byAgency' => $byAgency,
            'byType'   => array_slice($byType, 0, 10, true),
            'byAmphoe' => $byAmphoe,
        ],
        'items' => $sanitized,
    ];
}

function public_build_executive_summary(array $data, array $traffySummary): array {
    // 1. Water Level
    $waterNormal = 0;
    $waterWatch = 0;
    $waterCrit = 0;
    $topWater = null;
    foreach ($data['water'] as $w) {
        $st = (string)($w['status'] ?? '');
        $rk = (string)($w['risk_level'] ?? '');
        if ($rk === 'วิกฤต' || mb_strpos($st, 'ล้น') !== false || mb_strpos($st, 'วิกฤต') !== false) {
            $waterCrit++;
        } elseif (mb_strpos($st, 'มาก') !== false || mb_strpos($rk, 'เฝ้าระวัง') !== false) {
            $waterWatch++;
        } else {
            $waterNormal++;
        }
        if ($topWater === null) {
            $topWater = [
                'station_name' => $w['station_name'] ?? '-',
                'amphoe'       => $w['amphoe'] ?? '-',
                'status'       => $st ?: 'น้ำปกติ',
                'level_m'      => isset($w['current_water_level_m']) ? (float)$w['current_water_level_m'] : null,
                'rain_3d_mm'   => isset($w['forecast_rain_24h_mm']) ? (float)$w['forecast_rain_24h_mm'] : 0.0,
            ];
        }
    }

    // 2. Rainfall
    $rainingCnt = 0;
    $heavyCnt = 0;
    $maxRainMm = 0.0;
    $maxRainStation = '-';
    $maxRainLocation = '-';
    foreach ($data['rainfall'] as $r) {
        $mm = (float)($r['rain_mm'] ?? 0);
        if ($mm > 0) $rainingCnt++;
        if ($mm > 35) $heavyCnt++;
        if (($mm >= $maxRainMm && $maxRainStation === '-') || $mm > $maxRainMm) {
            $maxRainMm = $mm;
            $maxRainStation = (string)($r['station_name'] ?? '-');
            $maxRainLocation = (string)($r['location'] ?? '-');
        }
    }

    // 3. Drought / Reservoirs (36 total, 3 large spotlight)
    $totCap = 0.0;
    $totVol = 0.0;
    $largeDams = [];
    foreach ($data['drought'] as $d) {
        $cap = is_numeric($d['capacity_m_cum'] ?? null) ? (float)$d['capacity_m_cum'] : 0.0;
        $vol = is_numeric($d['water_volume_m_cum'] ?? null) ? (float)$d['water_volume_m_cum'] : 0.0;
        $totCap += $cap;
        $totVol += $vol;
        $dName = (string)($d['dam_name'] ?? '');
        $dType = (string)($d['dam_type'] ?? '');
        if (mb_strpos($dType, 'ใหญ่') !== false || in_array($dName, ['อ่างกิ่วลม', 'อ่างกิ่วคอหมา', 'อ่างแม่มอก'], true)) {
            $pctNum = $cap > 0 ? round(($vol / $cap) * 100, 1) : (float)str_replace('%', '', (string)($d['water_percent'] ?? '0'));
            $largeDams[] = [
                'dam_name' => $dName,
                'capacity' => round($cap, 2),
                'volume'   => round($vol, 2),
                'usable'   => is_numeric($d['usable_water_m_cum'] ?? null) ? round((float)$d['usable_water_m_cum'], 2) : null,
                'percent'  => $pctNum,
            ];
        }
    }
    $overallDamPct = $totCap > 0 ? round(($totVol / $totCap) * 100, 1) : 0.0;

    // 4. PM 2.5
    $maxPm = 0.0;
    $minPm = null;
    $sumPm = 0.0;
    $cntPm = 0;
    $overPmCnt = 0;
    $maxPmStation = '-';
    $maxPmAmphoe = '-';
    $maxPmStatus = 'ดีมาก';
    foreach ($data['pm25'] as $p) {
        if (!is_numeric($p['pm25_value'] ?? null)) continue;
        $v = (float)$p['pm25_value'];
        $sumPm += $v;
        $cntPm++;
        if ($v > 37.5) $overPmCnt++;
        if ($minPm === null || $v < $minPm) $minPm = $v;
        if (($v >= $maxPm && $maxPmStation === '-') || $v > $maxPm) {
            $maxPm = $v;
            $maxPmStation = (string)($p['station_name'] ?? '-');
            $maxPmAmphoe  = (string)($p['amphoe'] ?? '-');
            $maxPmStatus  = (string)($p['air_quality_status'] ?? 'ดี');
        }
    }
    $avgPm = $cntPm > 0 ? round($sumPm / $cntPm, 1) : 0.0;

    $wTotal = count($data['water']);
    $waterText = $waterCrit > 0
        ? "เฝ้าระวังระดับน้ำวิกฤต {$waterCrit} สถานี"
        : "ระดับน้ำปกติ {$waterNormal}/{$wTotal} สถานี";
    $rainText = $rainingCnt > 0
        ? "มีฝนตก {$rainingCnt} จุด (สูงสุด {$maxRainMm} มม. ที่ {$maxRainStation})"
        : "ไม่มีฝนตกในรอบ 24 ชม. (ตรวจสอบ " . count($data['rainfall']) . " สถานี)";
    $damText = "น้ำในอ่างเก็บน้ำรวม {$overallDamPct}% (" . round($totVol, 1) . "/" . round($totCap, 1) . " ล้าน ม³)";
    $pmText  = "ค่าฝุ่น PM 2.5 เฉลี่ย {$avgPm} µg/m³ (สูงสุด {$maxPm} µg/m³ · {$maxPmStatus})";
    $tfPct   = $traffySummary['completionRatePct'] ?? 0;

    return [
        'headline' => "{$waterText} · {$rainText} · {$damText} · {$pmText} · แก้ไข Traffy สำเร็จ {$tfPct}%",
        'water' => [
            'total'         => $wTotal,
            'normalCount'   => $waterNormal,
            'watchCount'    => $waterWatch,
            'criticalCount' => $waterCrit,
            'topStation'    => $topWater,
        ],
        'rainfall' => [
            'total'        => count($data['rainfall']),
            'rainingCount' => $rainingCnt,
            'heavyCount'   => $heavyCnt,
            'maxRainMm'    => $maxRainMm,
            'maxStation'   => $maxRainStation,
            'maxLocation'  => $maxRainLocation,
        ],
        'drought' => [
            'total'             => count($data['drought']),
            'totalCapacityMCum' => round($totCap, 2),
            'totalVolumeMCum'   => round($totVol, 2),
            'overallPercent'    => $overallDamPct,
            'largeDams'         => $largeDams,
        ],
        'pm25' => [
            'total'              => count($data['pm25']),
            'avgPm25'            => $avgPm,
            'maxPm25'            => $maxPm,
            'minPm25'            => $minPm ?? 0.0,
            'overThresholdCount' => $overPmCnt,
            'maxStation'         => $maxPmStation,
            'maxAmphoe'          => $maxPmAmphoe,
            'maxStatus'          => $maxPmStatus,
        ],
    ];
}

function handle_public_api_routes(string $method, string $path, ?PDO $pdo, array $body = []): bool {
    // 1. Admin API Key Management Routes (/api/public/admin/*)
    if (strpos($path, '/api/public/admin/') === 0) {
        if (is_strict_auth_required()) {
            $u = get_current_user_session();
            if (empty($u['fromCookie']) || empty($u['user']) || (($u['user']['role'] ?? '') !== 'admin')) {
                send_json(['success' => false, 'error' => 'Admin permission required'], 403);
            }
        }
        if ($path === '/api/public/admin/keys' && $method === 'GET') {
            send_json(['success' => true, 'keys' => public_list_api_keys()]);
        }
        if ($path === '/api/public/admin/keys' && $method === 'POST') {
            try {
                $created = public_create_api_key(
                    (string)($body['agencyName'] ?? ''),
                    is_array($body['scopes'] ?? null) ? $body['scopes'] : ['overview', 'environment', 'traffy'],
                    (int)($body['rateLimit'] ?? 600)
                );
                send_json(['success' => true, 'key' => $created]);
            } catch (Throwable $e) {
                send_json(['success' => false, 'error' => $e->getMessage()], 400);
            }
        }
        if ($path === '/api/public/admin/keys/revoke' && $method === 'POST') {
            $kid = trim((string)($body['keyId'] ?? ''));
            $ok = $kid !== '' && public_revoke_api_key($kid);
            send_json(['success' => $ok, 'message' => $ok ? 'เพิกถอน API Key สำเร็จ' : 'ไม่พบ API Key ที่ระบุ'], $ok ? 200 : 404);
        }
        return false;
    }

    if (strpos($path, '/api/public/') !== 0) {
        return false;
    }

    if ($method !== 'GET') {
        send_json(['success' => false, 'error' => 'Method Not Allowed: Public Open Data API permits GET only'], 405);
    }

    // Security check: validate API Key if sent, enforce key on /api/public/agency/* routes
    $agencyInfo = public_verify_api_key_if_present();
    if ($agencyInfo === false) {
        send_json(['success' => false, 'error' => 'Unauthorized: Invalid or revoked X-API-Key'], 401);
    }

    $isAgencyRoute = (strpos($path, '/api/public/agency/') === 0);
    $requireGlobalKey = (env_val('PUBLIC_API_REQUIRE_KEY', '0') === '1');
    if (($isAgencyRoute || $requireGlobalKey) && !is_array($agencyInfo)) {
        send_json([
            'success' => false,
            'error'   => 'Unauthorized: กรุณาส่ง Header "X-API-Key: ws2_ag_..." สำหรับดึงข้อมูลหน่วยงาน',
            'docs'    => './endpoint.php?r=/api/public/openapi',
        ], 401);
    }

    // Rate Limit enforcement
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $rlKey = is_array($agencyInfo) ? ('key_' . $agencyInfo['id']) : ('ip_' . hash('sha256', $clientIp));
    $rlMax = is_array($agencyInfo)
        ? (int)($agencyInfo['rateLimit'] ?? 600)
        : max(20, (int)env_val('PUBLIC_API_RATE_LIMIT', '120'));
    $rl = public_rate_limit_check($rlKey, $rlMax);
    if (empty($rl['allowed'])) {
        header('Retry-After: 60');
        send_json(['success' => false, 'error' => 'Rate Limit Exceeded (Too Many Requests): กรุณารอสักครู่แล้วเรียกใหม่'], 429);
    }

    // Audit Agency Key calls cleanly
    if (is_array($agencyInfo)) {
        sys_log_record([
            'module'         => 'public_api',
            'action'         => "Agency API Pull ({$path})",
            'status'         => 'success',
            'trigger_source' => 'agency_api',
            'summary'        => "หน่วยงาน [{$agencyInfo['agencyName']}] เรียก {$path}",
        ]);
    }

    $traffySess = function_exists('auth_get_public_traffy_session')
        ? auth_get_public_traffy_session()
        : ['authenticated' => false, 'canViewAllTraffy' => false, 'user' => null, 'csrfToken' => null];
    $canViewAllTraffy = !empty($traffySess['canViewAllTraffy']) || is_array($agencyInfo);

    // OpenAPI / Self-Documentation endpoint (HIGH-SECURITY: Strictly requires Staff/Executive Login Session or valid X-API-Key)
    if ($path === '/api/public/openapi') {
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');

        if (!$canViewAllTraffy) {
            sys_log_record([
                'module'         => 'security',
                'action'         => 'Blocked Unauthorized OpenAPI Access',
                'status'         => 'warning',
                'trigger_source' => 'public_api',
                'summary'        => "ปฏิเสธการเข้าถึง /api/public/openapi โดยไม่เข้าสู่ระบบ (IP: {$clientIp})",
            ]);
            send_json([
                'success' => false,
                'code'    => 'API_LOGIN_REQUIRED',
                'error'   => 'ส่วนเนื้อหา API และข้อมูลเปิดสงวนสิทธิ์เฉพาะเจ้าหน้าที่และผู้บริหารที่เข้าสู่ระบบแล้วเท่านั้น',
            ], 401);
        }

        send_json([
            'openapi' => '3.0.3',
            'info' => [
                'title'       => 'Lampang PAO Integrated Disaster & Traffy Open Data API',
                'version'     => '2.1.0',
                'description' => 'บริการข้อมูลบูรณาการ 5 ด้านและ Traffy Fondue จ.ลำปาง (สงวนสิทธิ์เข้าถึงเอกสารและเครื่องมือ API เฉพาะเจ้าหน้าที่/ผู้บริหารที่เข้าสู่ระบบแล้ว พร้อมคัดกรอง Zero-PII, Rate Limit และ X-API-Key แบบ SHA-256)',
            ],
            'securityControls' => [
                'loginRequired'   => 'Strictly requires authenticated Staff/Executive/Admin HttpOnly Session or valid SHA-256 X-API-Key',
                'readOnly'        => 'GET methods only',
                'piiRedaction'    => 'Automatically masks Phone numbers, Thai National IDs, Emails, LINE IDs, and removes raw_timeline',
                'rateLimit'       => 'Sliding 60-second window (HTTP 429 protection)',
                'agencyKeyAuth'   => 'SHA-256 hashed X-API-Key required for /api/public/agency/*',
                'auditLogging'    => 'All unauthorized attempts and agency pulls are recorded in system_log',
            ],
            'endpoints' => [
                ['path' => '/api/public/overview',                    'auth' => 'Public Summary / Staff Session', 'desc' => 'สรุปภาพรวม 5 ด้าน, จุดแข็งระบบ, และ Traffy summary'],
                ['path' => '/api/public/environment',                 'auth' => 'Public Summary / Staff Session', 'desc' => 'ข้อมูลสิ่งแวดล้อมล่าสุด (น้ำ, ฝน, อ่างฯ, PM 2.5)'],
                ['path' => '/api/public/traffy',                      'auth' => 'Public: Completed-Only | Staff Session: Full', 'desc' => 'สรุปสถิติและเรื่องร้องเรียน Traffy Fondue ลำปาง (คัดกรอง PII แล้ว)'],
                ['path' => '/api/public/traffy/nearby',               'auth' => 'Public: Completed-Only | Staff Session: Full', 'desc' => 'เช็คผลงานและเคสรอบพิกัด GPS / 13 อำเภอ จากฐานข้อมูลโดยตรง (ไม่เรียก API ภายนอก)'],
                ['path' => '/api/public/traffy/cases/{id}/timeline',  'auth' => 'Public: Completed-Only | Staff Session: Full', 'desc' => 'ไทม์ไลน์เหตุการณ์จริงรายเคส (Zero-PII public_timeline จากประวัติฐานข้อมูลจริง)'],
                ['path' => '/api/public/agency/traffy',               'auth' => 'Required: X-API-Key',            'desc' => 'Feed เฉพาะหน่วยงาน รองรับ ?agency=all|pao|other&state=...&format=json|csv'],
                ['path' => '/api/public/agency/all',                  'auth' => 'Required: X-API-Key',            'desc' => 'ข้อมูลบูรณาการครบทั้ง 5 ด้านสำหรับระบบภายนอกของหน่วยงาน'],
            ],
        ]);
    }

    // Database-only GPS & 13-Amphoe Geo-Lookup endpoint (fast MySQL query; zero external Traffy API calls)
    if ($path === '/api/public/traffy/nearby') {
        header('Cache-Control: private, no-store');
        $nearby = public_build_traffy_nearby($pdo, $_GET, $canViewAllTraffy);
        send_json([
            'success'       => true,
            'meta'          => [
                'generatedAt'        => date('c'),
                'dataSource'         => $nearby['source'],
                'piiProtected'       => true,
                'traffyAccessMode'   => $canViewAllTraffy ? 'staff_full' : 'public_completed_only',
                'rateLimitRemaining' => $rl['remaining'],
            ],
            'traffyAuth'    => [
                'authenticated'    => !empty($traffySess['authenticated']),
                'canViewAllTraffy' => $canViewAllTraffy,
                'user'             => $traffySess['user'] ?? null,
            ],
            'query'         => $nearby['query'],
            'summary'       => $nearby['summary'],
            'amphoeSummary' => $nearby['amphoeSummary'],
            'items'         => $nearby['items'],
        ]);
    }

    // Per-case Zero-PII Public Timeline endpoint (loaded on-demand, never exposes raw_timeline)
    if (preg_match('#^/api/public/traffy/cases/([^/]+)/timeline$#', $path, $tm)) {
        header('Cache-Control: private, no-store');
        $ticketId = rawurldecode($tm[1]);
        $bundle = public_build_case_timeline($pdo, $ticketId, $canViewAllTraffy);
        if ($bundle === null) {
            send_json(['success' => false, 'error' => 'ไม่พบเรื่องร้องเรียนที่ระบุ'], 404);
        }
        if (!empty($bundle['forbidden'])) {
            send_json([
                'success' => false,
                'code'    => 'STAFF_LOGIN_REQUIRED',
                'error'   => $bundle['error'] ?? 'สงวนสิทธิ์เฉพาะเจ้าหน้าที่และผู้บริหาร อบจ.ลำปาง กรุณาเข้าสู่ระบบ',
            ], 403);
        }
        send_json([
            'success'           => true,
            'meta'              => [
                'generatedAt'        => date('c'),
                'dataSource'         => $pdo !== null ? 'live_mysql' : 'cloud_fallback',
                'piiProtected'       => true,
                'traffyAccessMode'   => $canViewAllTraffy ? 'staff_full' : 'public_completed_only',
                'rateLimitRemaining' => $rl['remaining'],
            ],
            'case'              => $bundle['case'],
            'public_timeline'   => $bundle['public_timeline'],
            'expectedNextSteps' => $bundle['expectedNextSteps'],
            'historyCount'      => $bundle['historyCount'],
        ]);
    }

    $data = public_load_data_sources($pdo);
    $traffy = public_build_traffy_stats($data['complaints'], null, $canViewAllTraffy);
    $execSummary = public_build_executive_summary($data, $traffy['summary']);

    $maxRecAt = function (array $rows): ?string {
        $best = null;
        $bestTs = 0;
        foreach ($rows as $r) {
            $t = trim((string)($r['recorded_at'] ?? ''));
            if ($t === '') continue;
            $ts = strtotime($t);
            if ($ts !== false && $ts >= $bestTs) {
                $bestTs = $ts;
                $best = $t;
            }
        }
        return $best;
    };

    $envMeta = [
        'waterCount'        => count($data['water']),
        'waterCritical'     => $execSummary['water']['criticalCount'],
        'waterWatch'        => $execSummary['water']['watchCount'],
        'waterNormal'       => $execSummary['water']['normalCount'],
        'rainfallCount'     => count($data['rainfall']),
        'rainfallRaining'   => $execSummary['rainfall']['rainingCount'],
        'maxRainMm'         => $execSummary['rainfall']['maxRainMm'],
        'maxRainStation'    => $execSummary['rainfall']['maxStation'],
        'droughtCount'      => count($data['drought']),
        'overallDamPercent' => $execSummary['drought']['overallPercent'],
        'totalDamVolMCum'   => $execSummary['drought']['totalVolumeMCum'],
        'totalDamCapMCum'   => $execSummary['drought']['totalCapacityMCum'],
        'pm25Count'         => count($data['pm25']),
        'avgPm25'           => $execSummary['pm25']['avgPm25'],
        'maxPm25'           => $execSummary['pm25']['maxPm25'],
        'maxPm25Station'    => $execSummary['pm25']['maxStation'],
        'maxPm25Status'     => $execSummary['pm25']['maxStatus'],
        'latestWaterAt'     => $maxRecAt($data['water']),
        'latestRainfallAt'  => $maxRecAt($data['rainfall']),
        'latestDroughtAt'   => $maxRecAt($data['drought']),
        'latestPm25At'      => $maxRecAt($data['pm25']),
    ];

    $metaHeader = [
        'generatedAt'        => date('c'),
        'dataSource'         => $data['source'],
        'piiProtected'       => true,
        'traffyAccessMode'   => $canViewAllTraffy ? 'staff_full' : 'public_completed_only',
        'authenticatedAgency'=> is_array($agencyInfo) ? $agencyInfo['agencyName'] : null,
        'rateLimitRemaining' => $rl['remaining'],
    ];

    $traffyAuthMeta = [
        'authenticated'    => !empty($traffySess['authenticated']),
        'canViewAllTraffy' => $canViewAllTraffy,
        'user'             => $traffySess['user'] ?? null,
    ];

    // Prevent shared/proxy caching of session-scoped Traffy responses
    header($path === '/api/public/environment' ? 'Cache-Control: public, max-age=30' : 'Cache-Control: private, no-store');

    if ($path === '/api/public/overview') {
        send_json([
            'success'          => true,
            'meta'             => $metaHeader,
            'organization'     => 'องค์การบริหารส่วนจังหวัดลำปาง (อบจ.ลำปาง)',
            'executiveSummary' => $execSummary,
            'highlights'       => [
                ['title' => 'บูรณาการ 5 มิติครบจังหวัด', 'desc' => "น้ำ {$envMeta['waterCount']} สถานี, ฝน {$envMeta['rainfallCount']} สถานี, อ่างฯ {$envMeta['droughtCount']} แห่ง, ฝุ่น PM2.5 {$envMeta['pm25Count']} จุด และ Traffy Fondue {$traffy['summary']['total']} เรื่อง"],
                ['title' => 'ครบทั้ง 36 อ่างฯ + ฝน 3 วัน', 'desc' => 'ติดตามอ่างใหญ่ 3 แห่ง (กิ่วลม, กิ่วคอหมา, แม่มอก) กลาง/เล็ก 33 แห่ง พร้อมค่าฝนสะสม 3 วันล่วงหน้า'],
                ['title' => 'เก็บข้อมูล 24 ชม. + Cloud Failover', 'desc' => 'เก็บอัตโนมัติ 48 รอบ/วัน พร้อม Local Spool, Auto Backup และ GitHub Snapshot สำรอง'],
                ['title' => 'Open Data API ปลอดภัยระดับหน่วยงาน', 'desc' => 'คัดกรองข้อมูลส่วนบุคคล (Zero-PII), จำกัด Rate Limit และใช้ SHA-256 X-API-Key'],
            ],
            'environment'      => $envMeta,
            'traffyAuth'       => $traffyAuthMeta,
            'traffySummary'    => $traffy['summary'],
            'traffyBreakdown'  => $traffy['breakdown'],
        ]);
    }

    if ($path === '/api/public/environment') {
        $domainParam = (string)($_GET['domain'] ?? 'all');
        $payload = [
            'success' => true,
            'meta'    => $metaHeader,
            'summary' => $envMeta,
        ];
        if ($domainParam === 'all' || $domainParam === 'water')    $payload['water']    = $data['water'];
        if ($domainParam === 'all' || $domainParam === 'rainfall') $payload['rainfall'] = $data['rainfall'];
        if ($domainParam === 'all' || $domainParam === 'drought')  $payload['drought']  = $data['drought'];
        if ($domainParam === 'all' || $domainParam === 'pm25')     $payload['pm25']     = $data['pm25'];
        send_json($payload);
    }

    if ($path === '/api/public/traffy') {
        $page = max((int)($_GET['page'] ?? 1), 1);
        $limit = min(max((int)($_GET['limit'] ?? ($_GET['page_size'] ?? 20)), 1), 100);
        $totalItems = count($traffy['items']);
        $offset = ($page - 1) * $limit;
        $pagedItems = array_slice($traffy['items'], $offset, $limit);
        send_json([
            'success'    => true,
            'meta'       => $metaHeader,
            'traffyAuth' => $traffyAuthMeta,
            'summary'    => $traffy['summary'],
            'breakdown'  => $traffy['breakdown'],
            'pagination' => [
                'page'       => $page,
                'pageSize'   => $limit,
                'totalItems' => $totalItems,
                'totalPages' => max(1, (int)ceil($totalItems / $limit)),
                'hasMore'    => ($offset + $limit) < $totalItems,
            ],
            'items'      => $pagedItems,
        ]);
    }

    if ($path === '/api/public/agency/traffy') {
        if (is_array($agencyInfo) && !in_array('traffy', $agencyInfo['scopes'] ?? ['traffy'], true)) {
            send_json(['success' => false, 'error' => 'Forbidden: API Key lacks traffy scope'], 403);
        }
        $agencyFilter = strtolower(trim((string)($_GET['agency'] ?? 'all')));
        $stateFilter  = trim((string)($_GET['state'] ?? ''));
        $limit        = min(max((int)($_GET['limit'] ?? 100), 1), 250);
        $format       = strtolower(trim((string)($_GET['format'] ?? 'json')));

        $filtered = array_values(array_filter($traffy['items'], function ($it) use ($agencyFilter, $stateFilter) {
            if ($agencyFilter === 'pao' && mb_strpos($it['agency_status'], 'อบจ.') === false) return false;
            if ($agencyFilter === 'other' && mb_strpos($it['agency_status'], 'อบจ.') !== false) return false;
            if ($stateFilter !== '' && $it['state_name'] !== $stateFilter) return false;
            return true;
        }));
        $filtered = array_slice($filtered, 0, $limit);

        if ($format === 'csv') {
            $csv = "\xEF\xBB\xBFticket_id,state_name,agency_status,problem_type,org_name,area,summary,ticket_datetime,satisfaction_stars,recorded_at\n";
            foreach ($filtered as $it) {
                $csv .= sprintf("\"%s\",\"%s\",\"%s\",\"%s\",\"%s\",\"%s\",\"%s\",\"%s\",%s,\"%s\"\n",
                    str_replace('"', '""', $it['ticket_id']),
                    str_replace('"', '""', $it['state_name']),
                    str_replace('"', '""', $it['agency_status']),
                    str_replace('"', '""', $it['problem_type']),
                    str_replace('"', '""', $it['org_name']),
                    str_replace('"', '""', $it['area']),
                    str_replace('"', '""', $it['summary']),
                    str_replace('"', '""', $it['ticket_datetime']),
                    $it['satisfaction_stars'] ?? '',
                    str_replace('"', '""', $it['recorded_at'])
                );
            }
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="Lampang_Traffy_Agency_Feed.csv"');
            echo $csv;
            exit;
        }

        send_json([
            'success' => true,
            'meta'    => $metaHeader,
            'count'   => count($filtered),
            'summary' => $traffy['summary'],
            'items'   => $filtered,
        ]);
    }

    if ($path === '/api/public/agency/all') {
        send_json([
            'success'     => true,
            'meta'        => $metaHeader,
            'environment' => [
                'summary'  => $envMeta,
                'water'    => $data['water'],
                'rainfall' => $data['rainfall'],
                'drought'  => $data['drought'],
                'pm25'     => $data['pm25'],
            ],
            'traffy'      => $traffy,
        ]);
    }

    send_json(['success' => false, 'error' => 'Public API Endpoint Not Found'], 404);
}
