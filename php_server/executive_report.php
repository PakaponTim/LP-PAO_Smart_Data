<?php
// =========================================================================
// LP-PAO Smart Data — Executive Custom Report Builder (Daily / Weekly / Monthly / Custom)
// Supports Word (.docx) & PDF (.pdf) via Node/Puppeteer Chart Engine when available,
// with 100% pure PHP 7.2+ OOXML (.docx via ZipArchive) & A4 Print-Ready HTML/PDF fallback
// so production PHP-only servers work seamlessly with zero Node dependency.
// =========================================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/system_log.php';

function exec_report_thai_date(string $ymd): string {
    $months = [
        1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน',
        5 => 'พฤษภาคม', 6 => 'มิถุนายน', 7 => 'กรกฎาคม', 8 => 'สิงหาคม',
        9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม'
    ];
    $ts = strtotime($ymd);
    if (!$ts) return $ymd;
    return (int)date('j', $ts) . ' ' . $months[(int)date('n', $ts)] . ' ' . ((int)date('Y', $ts) + 543);
}

function exec_report_resolve_window(string $period, ?string $targetDate, ?string $startDate, ?string $endDate): array {
    $validDate = function (?string $d): ?string {
        if ($d && preg_match('/^\d{4}-\d{2}-\d{2}/', trim($d), $m)) return $m[0];
        return null;
    };

    $td = $validDate($targetDate) ?: date('Y-m-d');
    $sd = $validDate($startDate);
    $ed = $validDate($endDate);

    if ($period === 'custom' && $sd && $ed) {
        return [
            'period'   => 'custom',
            'start'    => $sd . ' 00:00:00',
            'end'      => $ed . ' 23:59:59',
            'startYmd' => $sd,
            'endYmd'   => $ed,
            'title'    => 'รายงานสรุปสถานการณ์น้ำและภัยพิบัติ (กำหนดช่วงเวลาพิเศษ)',
            'subtitle' => 'ข้อมูลระหว่างวันที่ ' . exec_report_thai_date($sd) . ' ถึง ' . exec_report_thai_date($ed),
        ];
    }
    if ($period === 'daily') {
        return [
            'period'   => 'daily',
            'start'    => $td . ' 00:00:00',
            'end'      => $td . ' 23:59:59',
            'startYmd' => $td,
            'endYmd'   => $td,
            'title'    => 'รายงานสรุปสถานการณ์น้ำและสิ่งแวดล้อมประจำวัน',
            'subtitle' => 'ประจำวันที่ ' . exec_report_thai_date($td) . ' (เวลา 00:00 – 23:59 น.)',
        ];
    }
    if ($period === 'weekly') {
        $endTs = strtotime($td) ?: time();
        $startYmd = date('Y-m-d', strtotime('-6 days', $endTs));
        $endYmd = date('Y-m-d', $endTs);
        return [
            'period'   => 'weekly',
            'start'    => $startYmd . ' 00:00:00',
            'end'      => $endYmd . ' 23:59:59',
            'startYmd' => $startYmd,
            'endYmd'   => $endYmd,
            'title'    => 'รายงานสรุปสถานการณ์น้ำและภัยแล้งประจำสัปดาห์',
            'subtitle' => 'ระหว่างวันที่ ' . exec_report_thai_date($startYmd) . ' ถึง ' . exec_report_thai_date($endYmd),
        ];
    }

    // Default: monthly
    $ts = strtotime($td) ?: time();
    $year = (int)date('Y', $ts);
    $month = (int)date('n', $ts);
    $startYmd = sprintf('%04d-%02d-01', $year, $month);
    $endYmd = date('Y-m-t', $ts);
    $months = [
        1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน',
        5 => 'พฤษภาคม', 6 => 'มิถุนายน', 7 => 'กรกฎาคม', 8 => 'สิงหาคม',
        9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม'
    ];
    return [
        'period'   => 'monthly',
        'start'    => $startYmd . ' 00:00:00',
        'end'      => $endYmd . ' 23:59:59',
        'startYmd' => $startYmd,
        'endYmd'   => $endYmd,
        'title'    => 'รายงานสรุปสถานการณ์น้ำและภัยแล้งประจำเดือน ' . $months[$month] . ' ' . ($year + 543),
        'subtitle' => 'ข้อมูลระหว่างวันที่ ' . exec_report_thai_date($startYmd) . ' ถึง ' . exec_report_thai_date($endYmd),
    ];
}

function exec_report_try_node_cli(array $opts): ?array {
    if (!function_exists('exec')) return null;
    $cliScript = LP_PAO_ROOT . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'run_exec_report_cli.mjs';
    $svcScript = LP_PAO_ROOT . DIRECTORY_SEPARATOR . 'report_generator_service.js';
    if (!file_exists($cliScript) || !file_exists($svcScript)) return null;

    $ext = ($opts['format'] === 'pdf') ? 'pdf' : 'docx';
    $tmpOut = LP_PAO_RUNTIME_DIR . DIRECTORY_SEPARATOR . 'exec_report_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;

    $cmdParts = [
        'node',
        escapeshellarg($cliScript),
        '--period=' . escapeshellarg($opts['period']),
        '--format=' . escapeshellarg($ext),
        '--out=' . escapeshellarg($tmpOut),
        '--sections=' . escapeshellarg(json_encode($opts['sections'], JSON_UNESCAPED_UNICODE)),
    ];
    if (!empty($opts['targetDate'])) $cmdParts[] = '--targetDate=' . escapeshellarg($opts['targetDate']);
    if (!empty($opts['startDate']))  $cmdParts[] = '--startDate=' . escapeshellarg($opts['startDate']);
    if (!empty($opts['endDate']))    $cmdParts[] = '--endDate=' . escapeshellarg($opts['endDate']);

    $cmd = implode(' ', $cmdParts) . ' 2>&1';
    $output = [];
    $exitCode = 1;
    @exec($cmd, $output, $exitCode);

    if ($exitCode === 0 && file_exists($tmpOut) && filesize($tmpOut) > 100) {
        $bytes = file_get_contents($tmpOut);
        @unlink($tmpOut);
        $meta = null;
        for ($i = count($output) - 1; $i >= 0; $i--) {
            $dec = json_decode(trim($output[$i]), true);
            if (is_array($dec) && !empty($dec['ok'])) { $meta = $dec; break; }
        }
        return [
            'buffer'      => $bytes,
            'filename'    => $meta['filename'] ?? ("Executive_Report_{$opts['period']}.{$ext}"),
            'contentType' => $meta['contentType'] ?? ($ext === 'pdf'
                ? 'application/pdf'
                : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
            'engine'      => 'node',
        ];
    }

    if (file_exists($tmpOut)) @unlink($tmpOut);
    return null;
}

function exec_report_xml_esc(string $s): string {
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function exec_report_query_data(PDO $pdo, array $win, array $sections): array {
    $data = [
        'waterStats' => [],
        'waterKpi'   => ['total_records' => 0, 'active_stations' => 0, 'prov_avg_wl' => 0, 'prov_avg_rain' => 0, 'warning_counts' => 0],
        'damStats'   => [],
        'pm25Kpi'    => ['avg_pm25' => 0, 'max_pm25' => 0, 'stations' => 0],
        'compKpi'    => ['total_complaints' => 0, 'resolved_complaints' => 0, 'pending_complaints' => 0],
    ];

    if (!empty($sections['water']) || !empty($sections['riskIndex'])) {
        $st = $pdo->prepare("SELECT station_name, river, amphoe,
            ROUND(AVG(current_water_level_m), 2) AS avg_wl,
            ROUND(MAX(current_water_level_m), 2) AS max_wl,
            ROUND(AVG(left_bank_level_m), 2) AS bank_level,
            ROUND(MAX(current_rain_mm), 2) AS max_rain,
            COUNT(*) AS total_records
            FROM tbl_water_disaster_monitoring
            WHERE recorded_at BETWEEN ? AND ?
            GROUP BY station_name, river, amphoe
            ORDER BY max_wl DESC LIMIT 25");
        $st->execute([$win['start'], $win['end']]);
        $data['waterStats'] = $st->fetchAll() ?: [];

        $st2 = $pdo->prepare("SELECT COUNT(*) AS total_records, COUNT(DISTINCT station_name) AS active_stations,
            ROUND(AVG(current_water_level_m), 2) AS prov_avg_wl,
            ROUND(AVG(current_rain_mm), 2) AS prov_avg_rain,
            SUM(CASE WHEN bank_difference_m <= 0.5 AND left_bank_level_m > 0 THEN 1 ELSE 0 END) AS warning_counts
            FROM tbl_water_disaster_monitoring WHERE recorded_at BETWEEN ? AND ?");
        $st2->execute([$win['start'], $win['end']]);
        $data['waterKpi'] = $st2->fetch() ?: $data['waterKpi'];
    }

    if (!empty($sections['drought']) || !empty($sections['riskIndex'])) {
        $st = $pdo->prepare("SELECT dam_name, dam_type,
            ROUND(MAX(capacity_m_cum), 2) AS capacity,
            ROUND(AVG(water_volume_m_cum), 2) AS avg_volume,
            ROUND(AVG(water_percent), 1) AS avg_pct,
            ROUND(AVG(usable_water_m_cum), 2) AS avg_usable
            FROM tbl_drought_monitoring
            WHERE recorded_at BETWEEN ? AND ?
            GROUP BY dam_name, dam_type
            ORDER BY capacity DESC LIMIT 25");
        $st->execute([$win['start'], $win['end']]);
        $data['damStats'] = $st->fetchAll() ?: [];
    }

    if (!empty($sections['pm25'])) {
        $st = $pdo->prepare("SELECT ROUND(AVG(pm25_value), 1) AS avg_pm25, MAX(pm25_value) AS max_pm25, COUNT(DISTINCT station_name) AS stations
            FROM tbl_pm25_monitoring WHERE recorded_at BETWEEN ? AND ?");
        $st->execute([$win['start'], $win['end']]);
        $data['pm25Kpi'] = $st->fetch() ?: $data['pm25Kpi'];
    }

    if (!empty($sections['complaints'])) {
        $st = $pdo->prepare("SELECT COUNT(*) AS total_complaints,
            SUM(CASE WHEN state_name LIKE '%เสร็จสิ้น%' THEN 1 ELSE 0 END) AS resolved_complaints,
            SUM(CASE WHEN state_name LIKE '%รอรับเรื่อง%' THEN 1 ELSE 0 END) AS pending_complaints
            FROM tbl_complaints_monitoring
            WHERE COALESCE(recorded_at, created_at) BETWEEN ? AND ?
              AND (is_in_scope = 1 OR is_in_scope IS NULL)");
        $st->execute([$win['start'], $win['end']]);
        $data['compKpi'] = $st->fetch() ?: $data['compKpi'];
    }

    return $data;
}

function exec_report_build_php_docx(array $win, array $sections, array $data): array {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive extension is required to build DOCX');
    }

    $pXml = function (string $text, int $sizeHalfPt = 28, bool $bold = false, string $color = '1E293B', string $align = 'left'): string {
        $b = $bold ? '<w:b/>' : '';
        $jc = $align !== 'left' ? "<w:jc w:val=\"{$align}\"/>" : '';
        return '<w:p><w:pPr>' . $jc . '<w:spacing w:after="100"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="TH Sarabun New" w:hAnsi="TH Sarabun New" w:cs="TH Sarabun New"/>'
            . $b . '<w:color w:val="' . $color . '"/><w:sz w:val="' . $sizeHalfPt . '"/><w:szCs w:val="' . $sizeHalfPt . '"/></w:rPr>'
            . '<w:t xml:space="preserve">' . exec_report_xml_esc($text) . '</w:t></w:r></w:p>';
    };

    $tblXml = function (array $headers, array $rows): string {
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:color="CBD5E1"/><w:bottom w:val="single" w:sz="4" w:color="CBD5E1"/>'
            . '<w:left w:val="single" w:sz="4" w:color="CBD5E1"/><w:right w:val="single" w:sz="4" w:color="CBD5E1"/>'
            . '<w:insideH w:val="single" w:sz="4" w:color="E2E8F0"/><w:insideV w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '</w:tblBorders></w:tblPr>';
        $xml .= '<w:tr>';
        foreach ($headers as $h) {
            $xml .= '<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="E2E8F0"/></w:tcPr>'
                . '<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="TH Sarabun New" w:hAnsi="TH Sarabun New" w:cs="TH Sarabun New"/><w:b/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr><w:t>'
                . exec_report_xml_esc((string)$h) . '</w:t></w:r></w:p></w:tc>';
        }
        $xml .= '</w:tr>';
        foreach ($rows as $row) {
            $xml .= '<w:tr>';
            foreach ($row as $cell) {
                $xml .= '<w:tc><w:p><w:r><w:rPr><w:rFonts w:ascii="TH Sarabun New" w:hAnsi="TH Sarabun New" w:cs="TH Sarabun New"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr><w:t xml:space="preserve">'
                    . exec_report_xml_esc((string)$cell) . '</w:t></w:r></w:p></w:tc>';
            }
            $xml .= '</w:tr>';
        }
        return $xml . '</w:tbl>';
    };

    $body = '';
    $body .= $pXml('องค์การบริหารส่วนจังหวัดลำปาง (LP-PAO Smart Data)', 26, true, '047857', 'center');
    $body .= $pXml($win['title'], 36, true, '0F172A', 'center');
    $body .= $pXml($win['subtitle'], 28, false, '475569', 'center');
    $body .= $pXml('จัดทำเมื่อ: ' . exec_report_thai_date(date('Y-m-d')) . ' เวลา ' . date('H:i') . ' น.', 24, false, '64748B', 'center');

    if (!empty($sections['water'])) {
        $wk = $data['waterKpi'];
        $body .= $pXml('๑. สรุปสถานการณ์ระดับน้ำและปริมาณฝน', 32, true, '0284C7');
        $body .= $pXml("• สถานีตรวจวัดที่รายงานข้อมูล: {$wk['active_stations']} สถานี ({$wk['total_records']} เรคคอร์ด) | ระดับน้ำเฉลี่ย: {$wk['prov_avg_wl']} ม. | ฝนเฉลี่ย: {$wk['prov_avg_rain']} มม.", 26);
        $wRows = [];
        foreach (array_slice($data['waterStats'], 0, 15) as $r) {
            $wRows[] = [$r['station_name'] ?? '-', $r['amphoe'] ?? '-', $r['avg_wl'] ?? '-', $r['max_wl'] ?? '-', $r['bank_level'] ?? '-', $r['max_rain'] ?? '0'];
        }
        if (empty($wRows)) $wRows[] = ['ไม่พบข้อมูลในช่วงเวลานี้', '-', '-', '-', '-', '-'];
        $body .= $tblXml(['สถานีตรวจวัด', 'อำเภอ', 'เฉลี่ย (ม.)', 'สูงสุด (ม.)', 'ตลิ่ง (ม.)', 'ฝนสูงสุด (มม.)'], $wRows);
    }

    if (!empty($sections['drought'])) {
        $body .= $pXml('๒. สรุปสถานการณ์อ่างเก็บน้ำและภัยแล้ง', 32, true, '0284C7');
        $dRows = [];
        foreach (array_slice($data['damStats'], 0, 15) as $d) {
            $dRows[] = [$d['dam_name'] ?? '-', $d['dam_type'] ?? '-', $d['capacity'] ?? '-', $d['avg_volume'] ?? '-', ($d['avg_pct'] ?? 0) . '%', $d['avg_usable'] ?? '-'];
        }
        if (empty($dRows)) $dRows[] = ['ไม่พบข้อมูลอ่างเก็บน้ำในช่วงเวลานี้', '-', '-', '-', '-', '-'];
        $body .= $tblXml(['ชื่ออ่างเก็บน้ำ', 'ประเภท', 'ความจุ (ล้าน ม³)', 'ปริมาณน้ำ', '% ความจุ', 'น้ำใช้การได้'], $dRows);
    }

    if (!empty($sections['pm25'])) {
        $pk = $data['pm25Kpi'];
        $body .= $pXml('๓. คุณภาพอากาศและฝุ่นละออง PM 2.5', 32, true, '0284C7');
        $body .= $pXml("• จำนวนจุดตรวจวัด: {$pk['stations']} แห่ง | ค่าเฉลี่ยทั้งจังหวัด: " . ($pk['avg_pm25'] ?? 0) . " µg/m³ | ค่าสูงสุด: " . ($pk['max_pm25'] ?? 0) . " µg/m³", 26);
    }

    if (!empty($sections['complaints'])) {
        $ck = $data['compKpi'];
        $body .= $pXml('๔. สรุปเรื่องร้องเรียนประชาชน (Traffy Fondue)', 32, true, '0284C7');
        $body .= $pXml("• เรื่องร้องเรียนทั้งหมดในช่วงเวลา: {$ck['total_complaints']} เรื่อง | ดำเนินการเสร็จสิ้น: {$ck['resolved_complaints']} เรื่อง | รอรับเรื่อง: {$ck['pending_complaints']} เรื่อง", 26);
    }

    $docXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        . $body . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134"/></w:sectPr></w:body></w:document>';

    $tmp = LP_PAO_RUNTIME_DIR . DIRECTORY_SEPARATOR . 'php_docx_' . bin2hex(random_bytes(5)) . '.docx';
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/document.xml', $docXml);
    $zip->close();
    $bytes = file_get_contents($tmp);
    @unlink($tmp);

    $fn = $win['period'] === 'custom'
        ? "Executive_Report_Custom_{$win['startYmd']}_to_{$win['endYmd']}.docx"
        : "Executive_Report_{$win['period']}_{$win['startYmd']}.docx";
    return [
        'buffer'      => $bytes,
        'filename'    => $fn,
        'contentType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'engine'      => 'php_docx',
    ];
}

function exec_report_build_php_print_html(array $win, array $sections, array $data): array {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $html = '<!doctype html><html lang="th"><head><meta charset="utf-8"><title>' . $e($win['title']) . '</title>'
        . '<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;600;700&display=swap" rel="stylesheet">'
        . '<style>body{font-family:Sarabun,sans-serif;max-width:820px;margin:24px auto;padding:24px;color:#0f172a;line-height:1.5}'
        . 'h1{font-size:22px;margin:4px 0;color:#065f46}h2{font-size:17px;margin:22px 0 8px;color:#0369a1;border-bottom:2px solid #e2e8f0;padding-bottom:4px}'
        . 'table{width:100%;border-collapse:collapse;font-size:13px;margin-top:8px}th,td{border:1px solid #cbd5e1;padding:6px 8px;text-align:center}th{background:#f1f5f9}'
        . '.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:16px 0}.kpi{border:1px solid #cbd5e1;border-radius:10px;padding:10px;text-align:center;background:#f8fafc}'
        . '@media print{.no-print{display:none}}</style></head><body>'
        . '<div class="no-print" style="text-align:right;margin-bottom:12px"><button onclick="window.print()" style="padding:8px 16px;background:#065f46;color:#fff;border:0;border-radius:8px;cursor:pointer;font-weight:700">🖨️ พิมพ์ / บันทึกเป็น PDF</button></div>'
        . '<div style="text-align:center"><div style="font-weight:700;color:#047857">องค์การบริหารส่วนจังหวัดลำปาง (LP-PAO Smart Data)</div>'
        . '<h1>' . $e($win['title']) . '</h1><div style="color:#475569">' . $e($win['subtitle']) . '</div></div>';

    $html .= '<div class="kpis">'
        . '<div class="kpi"><div style="font-size:12px;color:#64748b">สถานีน้ำรายงาน</div><div style="font-size:20px;font-weight:700">' . (int)($data['waterKpi']['active_stations'] ?? 0) . '</div></div>'
        . '<div class="kpi"><div style="font-size:12px;color:#64748b">อ่างเก็บน้ำรายงาน</div><div style="font-size:20px;font-weight:700">' . count($data['damStats']) . '</div></div>'
        . '<div class="kpi"><div style="font-size:12px;color:#64748b">PM 2.5 เฉลี่ย</div><div style="font-size:20px;font-weight:700">' . $e($data['pm25Kpi']['avg_pm25'] ?? 0) . ' µg/m³</div></div>'
        . '<div class="kpi"><div style="font-size:12px;color:#64748b">เรื่องร้องเรียน</div><div style="font-size:20px;font-weight:700">' . (int)($data['compKpi']['total_complaints'] ?? 0) . '</div></div>'
        . '</div>';

    if (!empty($sections['water'])) {
        $html .= '<h2>๑. สถานการณ์ระดับน้ำและฝน</h2><table><thead><tr><th>สถานี</th><th>อำเภอ</th><th>เฉลี่ย (ม.)</th><th>สูงสุด (ม.)</th><th>ตลิ่ง (ม.)</th><th>ฝนสูงสุด (มม.)</th></tr></thead><tbody>';
        foreach (array_slice($data['waterStats'], 0, 15) as $r) {
            $html .= '<tr><td>' . $e($r['station_name'] ?? '-') . '</td><td>' . $e($r['amphoe'] ?? '-') . '</td><td>' . $e($r['avg_wl'] ?? '-') . '</td><td>' . $e($r['max_wl'] ?? '-') . '</td><td>' . $e($r['bank_level'] ?? '-') . '</td><td>' . $e($r['max_rain'] ?? '0') . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    if (!empty($sections['drought'])) {
        $html .= '<h2>๒. สถานการณ์อ่างเก็บน้ำ</h2><table><thead><tr><th>อ่างเก็บน้ำ</th><th>ประเภท</th><th>ความจุ (ล้าน ม³)</th><th>ปริมาณน้ำ</th><th>% ความจุ</th><th>น้ำใช้การได้</th></tr></thead><tbody>';
        foreach (array_slice($data['damStats'], 0, 15) as $d) {
            $html .= '<tr><td>' . $e($d['dam_name'] ?? '-') . '</td><td>' . $e($d['dam_type'] ?? '-') . '</td><td>' . $e($d['capacity'] ?? '-') . '</td><td>' . $e($d['avg_volume'] ?? '-') . '</td><td>' . $e(($d['avg_pct'] ?? 0) . '%') . '</td><td>' . $e($d['avg_usable'] ?? '-') . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '<script>setTimeout(function(){ window.print(); }, 450);</script></body></html>';

    return [
        'buffer'      => $html,
        'filename'    => "Executive_Report_{$win['period']}_{$win['startYmd']}.html",
        'contentType' => 'text/html; charset=utf-8',
        'engine'      => 'php_print_html',
    ];
}

function handle_generate_executive_summary_report(PDO $pdo): void {
    $t0 = microtime(true);
    $startedAt = date('Y-m-d H:i:s');
    $period = strtolower(trim((string)($_GET['period'] ?? 'monthly')));
    if (!in_array($period, ['daily', 'weekly', 'monthly', 'custom'], true)) {
        $period = 'monthly';
    }
    $format = strtolower(trim((string)($_GET['format'] ?? 'docx'))) === 'pdf' ? 'pdf' : 'docx';
    $targetDate = isset($_GET['targetDate']) ? trim((string)$_GET['targetDate']) : null;
    $startDate  = isset($_GET['startDate']) ? trim((string)$_GET['startDate']) : null;
    $endDate    = isset($_GET['endDate']) ? trim((string)$_GET['endDate']) : null;

    $rawSec = $_GET['sections'] ?? '';
    $sections = ['water' => true, 'drought' => true, 'riskIndex' => true, 'pm25' => true, 'complaints' => true];
    if (is_string($rawSec) && trim($rawSec) !== '') {
        $dec = json_decode($rawSec, true);
        if (is_array($dec)) {
            foreach ($sections as $k => $_) {
                if (array_key_exists($k, $dec)) $sections[$k] = (bool)$dec[$k];
            }
        }
    }

    $win = exec_report_resolve_window($period, $targetDate, $startDate, $endDate);

    // 1. Prefer Node/Puppeteer full chart engine when installed on host
    $result = exec_report_try_node_cli([
        'period'     => $period,
        'format'     => $format,
        'targetDate' => $targetDate,
        'startDate'  => $startDate,
        'endDate'    => $endDate,
        'sections'   => $sections,
    ]);

    // 2. Seamless Pure-PHP fallback for shared hosting without Node
    if ($result === null) {
        $data = exec_report_query_data($pdo, $win, $sections);
        $result = ($format === 'pdf')
            ? exec_report_build_php_print_html($win, $sections, $data)
            : exec_report_build_php_docx($win, $sections, $data);
    }

    sys_log_record([
        'module'         => 'report',
        'action'         => 'ออกรายงานผู้บริหาร (' . strtoupper($format) . ' / ' . $period . ')',
        'status'         => 'success',
        'trigger_source' => 'user',
        'started_at'     => $startedAt,
        'duration_ms'    => (int)round((microtime(true) - $t0) * 1000),
        'row_count'      => 1,
        'summary'        => "สร้างเล่มรายงาน {$result['filename']} ({$win['startYmd']} ถึง {$win['endYmd']}, engine={$result['engine']})",
        'meta'           => ['period' => $period, 'format' => $format, 'engine' => $result['engine'], 'filename' => $result['filename']],
    ]);

    header('Content-Type: ' . $result['contentType']);
    if (strpos($result['contentType'], 'text/html') === false) {
        header('Content-Disposition: attachment; filename="' . rawurlencode($result['filename']) . '"');
    }
    echo $result['buffer'];
    exit;
}
