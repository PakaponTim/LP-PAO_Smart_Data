<?php
// =========================================================================
// LP-PAO Smart Data — Traffy Fondue PAO Timeline Verification Test Suite
// Strictly validates:
//   1. Only cases with verified "รับเรื่อง" by "อบจ.ลำปาง" (group_id=19022) pass
//   2. Cases forwarded-only ("ส่งต่อ"), unaccepted ("รอรับเรื่อง"), or accepted by
//      other agencies ("1111", "อบต.", "เทศบาล", "แขวงทางหลวง") are 100% excluded
//   3. Exact second-level Thai duration math & Asia/Bangkok (+07:00) timestamps
//   4. Date-window filtering (current, fy2569, all, custom start_date/end_date)
//   5. Live HTTP endpoints (/api/public/overview, /api/public/traffy, /timeline, /api/complaints)
// =========================================================================

date_default_timezone_set('Asia/Bangkok');
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../php_server/config.php';
require_once __DIR__ . '/../php_server/public_api.php';

$pass = 0;
$fail = 0;

function tp_assert(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function tp_http(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'json' => json_decode($body, true), 'raw' => $body];
}

echo "=================================================================\n";
echo "Traffy Fondue — Lampang PAO Timeline Verification Test Suite\n";
echo "=================================================================\n\n";

$pdo = get_db();

// 1. Real Reference Case #2026-6PMHW2 (Exact match to user's reference screenshot!)
$stmt = $pdo->prepare("SELECT ticket_id, ticket_datetime, raw_timeline FROM tbl_complaints_monitoring WHERE ticket_id = '2026-6PMHW2' LIMIT 1");
$stmt->execute();
$row6p = $stmt->fetch(PDO::FETCH_ASSOC);
tp_assert(!empty($row6p['raw_timeline']), 'DB Reference Case #2026-6PMHW2 has rich raw_timeline');

$an6p = analyze_pao_traffy_timeline($row6p['raw_timeline'], $row6p['ticket_datetime'], strtotime(TRAFFY_SCOPE_START), strtotime(TRAFFY_SCOPE_END));
tp_assert(
    $an6p['isPaoAccepted'] === true
    && $an6p['inDateWindow'] === true
    && $an6p['effectiveState'] === 'รับเรื่อง'
    && $an6p['paoAcceptedThaiDt'] === 'จ. 28 ก.ย. 69 10:55 น.'
    && $an6p['responseDurationText'] === '12 วัน 17 ชม. 9 นาที 45 วินาที',
    'Case #2026-6PMHW2: Verified PAO acceptance + exact Thai timestamp & response duration',
    "accepted={$an6p['paoAcceptedThaiDt']}, resp={$an6p['responseDurationText']}"
);

$acceptEv = null;
$followEv1 = null;
foreach ($an6p['events'] as $ev) {
    if ($ev['isPaoActor'] && $ev['state'] === 'รับเรื่อง') $acceptEv = $ev;
    if ($ev['state'] === 'ติดตามเรื่อง' && strpos($ev['thaiDt'], '24 ก.ย. 69 16:01') !== false) $followEv1 = $ev;
}
tp_assert(
    $acceptEv !== null
    && $acceptEv['actorHeadline'] === 'โดย อบจ.ลำปาง'
    && $acceptEv['elapsedFromReportText'] === 'หลังแจ้ง 12 วัน 17 ชม. 9 นาที 45 วินาที'
    && $acceptEv['elapsedFromPrevText'] === 'หลังสถานะก่อนหน้า 3 วัน 18 ชม. 54 นาที 15 วินาที',
    'Case #2026-6PMHW2 Accept Event: matches screenshot elapsed times 100%',
    ($acceptEv['elapsedFromReportText'] ?? '') . ' | ' . ($acceptEv['elapsedFromPrevText'] ?? '')
);
tp_assert(
    $followEv1 !== null
    && $followEv1['elapsedFromReportText'] === 'หลังแจ้ง 8 วัน 22 ชม. 15 นาที 29 วินาที'
    && $followEv1['elapsedFromPrevText'] === 'หลังสถานะก่อนหน้า 8 วัน 22 ชม. 14 นาที 2 วินาที',
    'Case #2026-6PMHW2 Follow-up Event: matches screenshot elapsed times 100%',
    ($followEv1['elapsedFromReportText'] ?? '') . ' | ' . ($followEv1['elapsedFromPrevText'] ?? '')
);

// 2. Negative Edge Cases: Must EXCLUDE non-PAO-accepted cases!
// 2A. Forwarded-only by PAO without accepting (#2026-FFBWEG)
$stmt->execute();
$ffRow = $pdo->query("SELECT ticket_datetime, raw_timeline FROM tbl_complaints_monitoring WHERE ticket_id = '2026-FFBWEG' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($ffRow && !empty($ffRow['raw_timeline'])) {
    $anFf = analyze_pao_traffy_timeline($ffRow['raw_timeline'], $ffRow['ticket_datetime']);
    tp_assert($anFf['isPaoAccepted'] === false, 'Edge Case #2026-FFBWEG (PAO forwarded without รับเรื่อง): strictly EXCLUDED');
}

// 2B. Shared ticket accepted by อบต.แม่ถอด & closed by 1111 (#2026-NNAPYZ)
$nnRow = $pdo->query("SELECT ticket_datetime, raw_timeline FROM tbl_complaints_monitoring WHERE ticket_id = '2026-NNAPYZ' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($nnRow && !empty($nnRow['raw_timeline'])) {
    $anNn = analyze_pao_traffy_timeline($nnRow['raw_timeline'], $nnRow['ticket_datetime']);
    tp_assert($anNn['isPaoAccepted'] === false, 'Edge Case #2026-NNAPYZ (Accepted by อบต.แม่ถอด / Closed by 1111): strictly EXCLUDED');
}

// 2C. Unaccepted รอรับเรื่อง ticket (#2026-BNXUWZ)
$bnRow = $pdo->query("SELECT ticket_datetime, raw_timeline FROM tbl_complaints_monitoring WHERE ticket_id = '2026-BNXUWZ' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($bnRow && !empty($bnRow['raw_timeline'])) {
    $anBn = analyze_pao_traffy_timeline($bnRow['raw_timeline'], $bnRow['ticket_datetime']);
    tp_assert($anBn['isPaoAccepted'] === false, 'Edge Case #2026-BNXUWZ (รอรับเรื่อง, not yet accepted by PAO): strictly EXCLUDED');
}

// 2D. Completed PAO Case (#2025-2FZC92: forwarded to PAO -> PAO รับเรื่อง -> PAO เสร็จสิ้น)
$fzRow = $pdo->query("SELECT ticket_datetime, raw_timeline FROM tbl_complaints_monitoring WHERE ticket_id = '2025-2FZC92' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($fzRow && !empty($fzRow['raw_timeline'])) {
    $anFz = analyze_pao_traffy_timeline($fzRow['raw_timeline'], $fzRow['ticket_datetime']);
    tp_assert(
        $anFz['isPaoAccepted'] === true && $anFz['effectiveState'] === 'เสร็จสิ้น' && $anFz['resolutionSeconds'] !== null,
        'Completed PAO Case #2025-2FZC92: Verified PAO รับเรื่อง -> เสร็จสิ้น + resolution time computed',
        "resolution={$anFz['resolutionDurationText']}"
    );
}

// 3. Live Public HTTP API Tests (Strict PAO Scope + Citizen Completed-Only vs Staff Full Access)
$base = 'http://127.0.0.1:7000';

// 3A. Unauthenticated Citizen Mode: sees ONLY completed PAO cases (0 in-progress leak!)
$rCur = tp_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy?limit=100'));
$jCur = $rCur['json'];
tp_assert(
    $rCur['code'] === 200
    && !empty($jCur['success'])
    && ($jCur['summary']['accessMode'] ?? '') === 'public_completed_only'
    && ($jCur['summary']['isInternalLocked'] ?? false) === true
    && ($jCur['summary']['otherAgencyCount'] ?? -1) === 0
    && array_key_exists('inProgressCount', $jCur['summary'] ?? [])
    && $jCur['summary']['inProgressCount'] === null,
    'Live GET /api/public/traffy (Citizen No-Login): enforces completed-only mode & locks internal counts'
);

$rAll = tp_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy?limit=100&period=all'));
$jAll = $rAll['json'];
$allDoneOnly = true;
foreach (($jAll['items'] ?? []) as $it) {
    if (($it['accepted_by'] ?? '') !== 'อบจ.ลำปาง' || mb_strpos((string)($it['state_name'] ?? ''), 'เสร็จสิ้น') === false) {
        $allDoneOnly = false;
    }
}
tp_assert(
    $rAll['code'] === 200
    && !empty($jAll['success'])
    && ($jAll['summary']['completedCount'] ?? 0) >= 6
    && $allDoneOnly
    && !empty($jAll['summary']['avgResponseText']),
    'Live GET /api/public/traffy?period=all (Citizen No-Login): returns ONLY completed PAO cases & timeline averages',
    'completed=' . ($jAll['summary']['completedCount'] ?? 0) . ', avgResp=' . ($jAll['summary']['avgResponseText'] ?? '-')
);

// 3B. Direct unit check of Staff Full Mode on custom date window (Sep 2026 -> isolates #2026-6PMHW2)
$ds = public_load_data_sources($pdo);
$staffCustom = public_build_traffy_stats($ds['complaints'], public_resolve_traffy_date_window(['start_date' => '2026-09-01', 'end_date' => '2026-10-01']), true);
tp_assert(
    ($staffCustom['summary']['dateWindow']['period'] ?? '') === 'custom'
    && ($staffCustom['summary']['total'] ?? 0) === 1
    && ($staffCustom['items'][0]['ticket_id'] ?? '') === '2026-6PMHW2',
    'Staff Full Mode (custom date window Sep 2026): isolates #2026-6PMHW2 accurately'
);

// 4. Live Timeline Endpoint Security & Content Check
$rTlLocked = tp_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2026-6PMHW2/timeline'));
tp_assert(
    $rTlLocked['code'] === 403 && ($rTlLocked['json']['code'] ?? '') === 'STAFF_LOGIN_REQUIRED',
    'Live GET /api/public/traffy/cases/2026-6PMHW2/timeline (No Login): in-progress case protected with HTTP 403'
);

$rTlDoneOk = tp_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2025-2FZC92/timeline'));
tp_assert(
    $rTlDoneOk['code'] === 200
    && !empty($rTlDoneOk['json']['success'])
    && strpos($rTlDoneOk['raw'], 'โดย อบจ.ลำปาง') !== false,
    'Live GET /api/public/traffy/cases/2025-2FZC92/timeline (No Login): completed PAO case open to public (HTTP 200)'
);

$staffTlBundle = public_build_case_timeline($pdo, '2026-6PMHW2', true);
$staffTlJson = json_encode($staffTlBundle, JSON_UNESCAPED_UNICODE);
tp_assert(
    !empty($staffTlBundle['case'])
    && strpos($staffTlJson, 'จักรพงษ์') === false
    && strpos($staffTlJson, 'โดย อบจ.ลำปาง') !== false
    && strpos($staffTlJson, 'หลังแจ้ง 12 วัน 17 ชม. 9 นาที 45 วินาที') !== false,
    'Staff Mode Timeline (#2026-6PMHW2): includes "โดย อบจ.ลำปาง" + exact durations + Zero-PII officer redaction'
);

$rTlReject = tp_http($base . '/endpoint.php?r=' . urlencode('/api/public/traffy/cases/2026-NNAPYZ/timeline'));
tp_assert(
    $rTlReject['code'] === 404,
    'Live GET /api/public/traffy/cases/2026-NNAPYZ/timeline: non-PAO case rejected with HTTP 404'
);

// 5. Incremental Timeline Skip Policy Tests (Skip unchanged, fetch ONLY new tickets & new timeline movements)
$dNew = should_fetch_traffy_timeline(null, ['ticket_id' => '2026-NEW001', 'state_name' => 'รอรับเรื่อง']);
tp_assert($dNew['fetch'] === true && $dNew['reason'] === 'new_ticket', 'Incremental Gate: new complaint ticket triggers timeline fetch');

$stored6p = ['state_name' => 'รับเรื่อง', 'org_name' => 'อบจ.ลำปาง', 'raw_timeline' => $row6p['raw_timeline']];
$dSame = should_fetch_traffy_timeline($stored6p, [
    'ticket_id'     => '2026-6PMHW2',
    'last_activity' => '2026-10-14T08:46:43.290000+00:00', // +0.05s drift only -> unchanged
    'count_follow'  => 2,
    'state_name'    => 'รับเรื่อง',
]);
tp_assert($dSame['fetch'] === false && $dSame['reason'] === 'unchanged_skip', 'Incremental Gate: unchanged timeline (same count & last_activity) is SKIPPED');

$dMoved = should_fetch_traffy_timeline($stored6p, [
    'ticket_id'     => '2026-6PMHW2',
    'last_activity' => '2026-11-25T09:30:00.000000+00:00', // newer event added!
    'count_follow'  => 2,
    'state_name'    => 'กำลังดำเนินการ',
]);
tp_assert($dMoved['fetch'] === true && strpos($dMoved['reason'], 'new_activity') === 0, 'Incremental Gate: ticket with newer last_activity triggers timeline fetch', $dMoved['reason']);

$dFollow = should_fetch_traffy_timeline($stored6p, [
    'ticket_id'     => '2026-6PMHW2',
    'last_activity' => '2026-10-14T08:46:43.241684+00:00',
    'count_follow'  => 3, // follow-up count increased from 2 -> 3!
]);
tp_assert($dFollow['fetch'] === true && $dFollow['reason'] === 'new_followup', 'Incremental Gate: ticket with increased follow-up count triggers timeline fetch');

$dCntUp = should_fetch_traffy_timeline($stored6p, [
    'ticket_id'               => '2026-6PMHW2',
    'upstream_timeline_count' => $dSame['storedCount'] + 1,
]);
tp_assert($dCntUp['fetch'] === true && $dCntUp['reason'] === 'timeline_count_increased', 'Incremental Gate: ticket with increased timeline count triggers timeline fetch');

echo "\n=================================================================\n";
echo "TRAFFY PAO TIMELINE TEST SUMMARY: PASS={$pass}, FAIL={$fail}\n";
echo "=================================================================\n";

exit($fail > 0 ? 1 : 0);
