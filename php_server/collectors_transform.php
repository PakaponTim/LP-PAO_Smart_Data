<?php
// =========================================================================
// Water_System2 — Shared Pure Data Transformers for All 5 Source APIs
// Zero DB / Network dependency so both collectors.php & github_collect_snapshot.php
// produce 100% identical, verified fields matching lampang.thaiwater.net.
// =========================================================================

if (!function_exists('parse_float_or_null')) {
    function parse_float_or_null($val): ?float {
        if ($val === null || $val === '' || $val === '-') return null;
        $clean = str_replace(',', '', trim((string)$val));
        if (!is_numeric($clean)) return null;
        return (float)$clean;
    }
}

if (!function_exists('transform_thai_date')) {
    function transform_thai_date(?int $timestamp = null): string {
        if ($timestamp === null) $timestamp = time();
        $thaiMonths = [
            1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน',
            5 => 'พฤษภาคม', 6 => 'มิถุนายน', 7 => 'กรกฎาคม', 8 => 'สิงหาคม',
            9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม'
        ];
        return (int)date('j', $timestamp) . ' ' . $thaiMonths[(int)date('n', $timestamp)] . ' ' . ((int)date('Y', $timestamp) + 543);
    }
}

/**
 * Resolve Thai river basin name from explicit basin object or ThaiWater sub_basin_id.
 */
function resolve_lampang_basin_name(array $item, string $fallback = ''): string {
    $basin = trim((string)($item['basin']['basin_name']['th'] ?? ''));
    if ($basin !== '') return $basin;

    $subBasinId = trim((string)($item['station']['sub_basin_id'] ?? ($item['sub_basin_id'] ?? '')));
    if (strpos($subBasinId, '07') === 0) return 'ลุ่มน้ำวัง';
    if (strpos($subBasinId, '08') === 0) return 'ลุ่มน้ำยม';
    if (strpos($subBasinId, '06') === 0) return 'ลุ่มน้ำกก';

    return $fallback;
}

/**
 * Canonical 13 Amphoes of Lampang Province with reference coordinates for Geo-Matching.
 */
function get_lampang_13_amphoes_meta(): array {
    return [
        ['name' => 'เมืองลำปาง', 'lat' => 18.2888, 'lng' => 99.4920],
        ['name' => 'เกาะคา',     'lat' => 18.1880, 'lng' => 99.3880],
        ['name' => 'แม่เมาะ',    'lat' => 18.3050, 'lng' => 99.7180],
        ['name' => 'ห้างฉัตร',   'lat' => 18.3220, 'lng' => 99.3420],
        ['name' => 'แจ้ห่ม',     'lat' => 18.7120, 'lng' => 99.5560],
        ['name' => 'งาว',        'lat' => 18.7580, 'lng' => 99.9750],
        ['name' => 'วังเหนือ',   'lat' => 19.1460, 'lng' => 99.6180],
        ['name' => 'เถิน',       'lat' => 17.6120, 'lng' => 99.2180],
        ['name' => 'สบปราบ',     'lat' => 17.8780, 'lng' => 99.3450],
        ['name' => 'แม่พริก',    'lat' => 17.4480, 'lng' => 99.1320],
        ['name' => 'แม่ทะ',      'lat' => 18.1320, 'lng' => 99.6150],
        ['name' => 'เมืองปาน',   'lat' => 18.7950, 'lng' => 99.3750],
        ['name' => 'เสริมงาม',   'lat' => 18.0680, 'lng' => 99.2350],
    ];
}

/**
 * Extract canonical Lampang Amphoe name (1 of 13) from Thai address/location text.
 */
function extract_lampang_amphoe_from_text(string $text): string {
    $t = trim($text);
    if ($t === '') return '';
    // Priority 1: Explicit "อำเภอ..." or "อ...." prefix (prevents road names like "ถ.เกาะคา-ห้างฉัตร อ.ห้างฉัตร" from mis-matching)
    if (preg_match('/(?:อำเภอ|อ\.)\s*(เมืองลำปาง|เกาะคา|แม่เมาะ|ห้างฉัตร|แจ้ห่ม|งาว|วังเหนือ|เถิน|สบปราบ|แม่พริก|แม่ทะ|เมืองปาน|เสริมงาม|เมือง)/u', $t, $m)) {
        return $m[1] === 'เมือง' ? 'เมืองลำปาง' : $m[1];
    }
    // Priority 2: Direct district name match
    foreach (get_lampang_13_amphoes_meta() as $m) {
        $name = $m['name'];
        if (mb_strpos($t, $name) !== false) {
            return $name;
        }
    }
    if (mb_strpos($t, 'อ.เมือง') !== false || mb_strpos($t, 'อำเภอเมือง') !== false) {
        return 'เมืองลำปาง';
    }
    return '';
}

/**
 * Extract Tambon (subdistrict) name from Thai location text.
 */
function extract_lampang_tambon_from_text(string $text): string {
    if (preg_match('/(?:ต\.|ตำบล)\s*([ก-๙A-Za-z0-9]+)/u', $text, $m)) {
        return trim($m[1]);
    }
    return '';
}

/**
 * Resolve Lampang Amphoe from [lat, lng] using Lampang bounding box + Haversine nearest center.
 */
function resolve_lampang_amphoe_from_coords(float $lat, float $lng): ?array {
    if ($lat < 17.10 || $lat > 19.50 || $lng < 98.80 || $lng > 100.25) {
        return null;
    }
    $best = null;
    $bestDist = INF;
    foreach (get_lampang_13_amphoes_meta() as $m) {
        $dLat = deg2rad($lat - $m['lat']);
        $dLng = deg2rad($lng - $m['lng']);
        $a = sin($dLat / 2) * sin($dLat / 2)
           + cos(deg2rad($m['lat'])) * cos(deg2rad($lat)) * sin($dLng / 2) * sin($dLng / 2);
        $km = 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
        if ($km < $bestDist) {
            $bestDist = $km;
            $best = ['amphoe' => $m['name'], 'distanceKm' => round($km, 2)];
        }
    }
    return $best;
}

/**
 * Extract validated [latitude, longitude] from Traffy GeoJSON feature or PostgREST row.
 *
 * @return array{lat:?float, lng:?float}
 */
function extract_traffy_coords(array $feature, array $props): array {
    $lat = null;
    $lng = null;

    if (isset($feature['geometry']['coordinates']) && is_array($feature['geometry']['coordinates']) && count($feature['geometry']['coordinates']) >= 2) {
        $c0 = parse_float_or_null($feature['geometry']['coordinates'][0]);
        $c1 = parse_float_or_null($feature['geometry']['coordinates'][1]);
        if ($c0 !== null && $c1 !== null) {
            $lng = $c0;
            $lat = $c1;
        }
    }

    if (($lat === null || $lng === null) && isset($props['coords'])) {
        $rawC = $props['coords'];
        if (is_array($rawC) && count($rawC) >= 2) {
            $lng = parse_float_or_null($rawC[0]);
            $lat = parse_float_or_null($rawC[1]);
        } elseif (is_string($rawC) && strpos($rawC, ',') !== false) {
            $parts = array_map('trim', explode(',', trim($rawC, "[]() \t\n\r")));
            if (count($parts) >= 2) {
                $lng = parse_float_or_null($parts[0]);
                $lat = parse_float_or_null($parts[1]);
            }
        }
    }

    if ($lat === null || $lng === null) {
        $pLat = parse_float_or_null($props['latitude'] ?? ($props['lat'] ?? null));
        $pLng = parse_float_or_null($props['longitude'] ?? ($props['lng'] ?? ($props['lon'] ?? null)));
        if ($pLat !== null && $pLng !== null) {
            $lat = $pLat;
            $lng = $pLng;
        }
    }

    // Auto-fix swapped [lat, lng] vs [lng, lat] for Northern Thailand (lat ~17-19, lng ~98-100)
    if ($lat !== null && $lng !== null) {
        if ($lat > 90 && $lng < 30) {
            $tmp = $lat;
            $lat = $lng;
            $lng = $tmp;
        }
        if ($lat < 5.0 || $lat > 22.0 || $lng < 96.0 || $lng > 106.0) {
            return ['lat' => null, 'lng' => null];
        }
    }

    return [
        'lat' => $lat !== null ? round($lat, 7) : null,
        'lng' => $lng !== null ? round($lng, 7) : null,
    ];
}

/**
 * Clean Amphoe name consistently without duplicating trailing province name.
 */
function format_lampang_amphoe(string $amphoeRaw): string {
    $clean = trim(str_replace(['อำเภอ', 'อ.', 'จังหวัดลำปาง', 'จ.ลำปาง'], '', $amphoeRaw));
    $clean = trim(preg_replace('/\s+ลำปาง$/u', '', $clean));
    if ($clean === '') return '';
    return 'อำเภอ' . $clean;
}

/**
 * Normalize upstream timestamp strings into Asia/Bangkok Unix epoch seconds.
 */
function parse_upstream_datetime(?string $raw): ?int {
    $raw = trim((string)$raw);
    if ($raw === '' || $raw === '-') return null;
    $ts = strtotime($raw);
    return ($ts !== false && $ts > 0) ? $ts : null;
}

/**
 * 1. Transform ThaiWater30 provinces/rain24?province_code=52 JSON.
 *
 * @return array{rows:array, subdistrictRainAvg:array, districtRainAvg:array, observations:array}
 */
function transform_rainfall_items(array $json, ?int $nowTs = null): array {
    if ($nowTs === null) $nowTs = time();
    $items = $json['data'] ?? [];
    $thaiDate = transform_thai_date($nowTs);

    $rows = [];
    $seenIds = [];
    $seenNameIdx = [];
    $subdistrictRain = [];
    $districtRain = [];
    $observations = [];

    // Pre-scan base names so stations sharing the same name (e.g. เถิน สสน. vs อต.) are preserved distinctly
    $baseNameCounts = [];
    $baseNameAgencies = [];
    foreach ($items as $it) {
        $bn = trim((string)($it['station']['tele_station_name']['th'] ?? ''));
        if ($bn === '') continue;
        $baseNameCounts[$bn] = ($baseNameCounts[$bn] ?? 0) + 1;
        $ag = trim((string)($it['agency']['agency_shortname']['th'] ?? ''));
        if ($ag !== '') $baseNameAgencies[$bn][$ag] = true;
    }

    foreach ($items as $item) {
        $baseName = trim((string)($item['station']['tele_station_name']['th'] ?? ''));
        if ($baseName === '') continue;

        $stationId = trim((string)($item['station']['id'] ?? ''));
        if ($stationId !== '' && isset($seenIds[$stationId])) continue;
        if ($stationId !== '') $seenIds[$stationId] = true;

        $tumbon = trim((string)($item['geocode']['tumbon_name']['th'] ?? ''));
        $amphoeRaw = trim((string)($item['geocode']['amphoe_name']['th'] ?? ''));
        $agencyShort = trim((string)($item['agency']['agency_shortname']['th'] ?? ''));
        $basin = resolve_lampang_basin_name($item, '');

        $stationName = $baseName;
        if (($baseNameCounts[$baseName] ?? 0) > 1) {
            if (count($baseNameAgencies[$baseName] ?? []) > 1 && $agencyShort !== '') {
                $stationName = "{$baseName} ({$agencyShort})";
            } elseif ($tumbon !== '') {
                $stationName = "{$baseName} (ต.{$tumbon})";
            } elseif ($amphoeRaw !== '') {
                $stationName = "{$baseName} (อ.{$amphoeRaw})";
            } elseif ($stationId !== '') {
                $stationName = "{$baseName} (#{$stationId})";
            }
        }

        $locParts = [];
        if ($tumbon !== '') $locParts[] = "ต.{$tumbon}";
        if ($amphoeRaw !== '') $locParts[] = "อ.{$amphoeRaw}";
        $location = !empty($locParts) ? implode(' ', $locParts) : 'จ.ลำปาง';

        $rainVal = parse_float_or_null($item['rain_24h'] ?? 0);
        if ($rainVal === null) $rainVal = 0.0;

        // Match lampang.thaiwater.net/rainfall table labels & historical DB categories
        $rainStatus = 'ไม่มีฝน';
        if ($rainVal > 90) $rainStatus = 'ฝนตกหนักมาก';
        elseif ($rainVal > 35) $rainStatus = 'หนัก';
        elseif ($rainVal > 10) $rainStatus = 'ปานกลาง';
        elseif ($rainVal > 0) $rainStatus = 'เล็กน้อย';

        $dtRaw = trim((string)($item['rainfall_datetime'] ?? ''));
        $dtTs = parse_upstream_datetime($dtRaw);
        $measuredTime = (strlen($dtRaw) >= 16) ? substr($dtRaw, 11, 5) . ' น.' : date('H:i', $nowTs) . ' น.';

        // If display name still collides (same name + same tambon), keep the fresher timestamp
        if (isset($seenNameIdx[$stationName])) {
            $prevIdx = $seenNameIdx[$stationName];
            $prevTs = (int)($observations[$prevIdx]['ts'] ?? 0);
            if ($dtTs !== null && $dtTs > $prevTs) {
                $rows[$prevIdx] = [
                    'station_name'  => mb_substr($stationName, 0, 150),
                    'location'      => mb_substr($location, 0, 150),
                    'river_basin'   => mb_substr($basin, 0, 100),
                    'rain_mm'       => $rainVal,
                    'rain_status'   => $rainStatus,
                    'measured_time' => $measuredTime,
                    'record_date'   => $thaiDate
                ];
                $observations[$prevIdx] = [
                    'station'  => $stationName,
                    'agency'   => $agencyShort,
                    'datetime' => $dtRaw,
                    'ts'       => $dtTs,
                    'value'    => $rainVal
                ];
            }
            continue;
        }

        $idx = count($rows);
        $seenNameIdx[$stationName] = $idx;
        $rows[] = [
            'station_name'  => mb_substr($stationName, 0, 150),
            'location'      => mb_substr($location, 0, 150),
            'river_basin'   => mb_substr($basin, 0, 100),
            'rain_mm'       => $rainVal,
            'rain_status'   => $rainStatus,
            'measured_time' => $measuredTime,
            'record_date'   => $thaiDate
        ];

        $observations[] = [
            'station'  => $stationName,
            'agency'   => $agencyShort,
            'datetime' => $dtRaw,
            'ts'       => $dtTs,
            'value'    => $rainVal
        ];

        $amphoeKey = format_lampang_amphoe($amphoeRaw);
        if ($amphoeKey !== '') {
            $districtRain[$amphoeKey][] = $rainVal;
            if ($tumbon !== '') {
                $subdistrictRain["{$tumbon}_{$amphoeKey}"][] = $rainVal;
            }
        }
    }

    $subAvg = [];
    foreach ($subdistrictRain as $k => $arr) {
        $subAvg[$k] = array_sum($arr) / count($arr);
    }
    $distAvg = [];
    foreach ($districtRain as $k => $arr) {
        $distAvg[$k] = array_sum($arr) / count($arr);
    }

    return [
        'rows' => $rows,
        'subdistrictRainAvg' => $subAvg,
        'districtRainAvg' => $distAvg,
        'observations' => $observations
    ];
}

/**
 * Transform ThaiWater30 provinces/rain3d?province_code=52 JSON into subdistrict & district 3-day accumulation maps.
 *
 * @return array{subdistrictRain3dAvg:array, districtRain3dAvg:array, districtRain3dMax:array, count:int}
 */
function transform_rain3d_maps(array $json): array {
    $items = $json['data'] ?? [];
    $sub = [];
    $dist = [];
    $seen = [];

    foreach ($items as $item) {
        $stationName = trim((string)($item['station']['tele_station_name']['th'] ?? ''));
        if ($stationName === '' || isset($seen[$stationName])) continue;
        $seen[$stationName] = true;

        $val = parse_float_or_null($item['rain_3d'] ?? null);
        if ($val === null) continue;

        $tumbon = trim((string)($item['geocode']['tumbon_name']['th'] ?? ''));
        $amphoeKey = format_lampang_amphoe((string)($item['geocode']['amphoe_name']['th'] ?? ''));
        if ($amphoeKey !== '') {
            $dist[$amphoeKey][] = $val;
            if ($tumbon !== '') {
                $sub["{$tumbon}_{$amphoeKey}"][] = $val;
            }
        }
    }

    $subAvg = [];
    foreach ($sub as $k => $arr) {
        $subAvg[$k] = round(array_sum($arr) / count($arr), 2);
    }
    $distAvg = [];
    $distMax = [];
    foreach ($dist as $k => $arr) {
        $distAvg[$k] = round(array_sum($arr) / count($arr), 2);
        $distMax[$k] = round(max($arr), 2);
    }

    return [
        'subdistrictRain3dAvg' => $subAvg,
        'districtRain3dAvg' => $distAvg,
        'districtRain3dMax' => $distMax,
        'count' => count($seen)
    ];
}

/**
 * 2. Transform ThaiWater30 provinces/waterlevel?province_code=52 JSON.
 *
 * @return array{rows:array, observations:array}
 */
function transform_water_level_items(array $json, array $rain24Result, array $rain3dResult = []): array {
    $items = $json['data'] ?? [];
    $rows = [];
    $seenStations = [];
    $observations = [];

    foreach ($items as $item) {
        $stationName = trim((string)($item['station']['tele_station_name']['th'] ?? ''));
        if ($stationName === '' || isset($seenStations[$stationName])) continue;
        $seenStations[$stationName] = true;

        // Historical table in tbl_water_disaster_monitoring uses main basin name (ลุ่มน้ำวัง / ลุ่มน้ำยม)
        $basinName = resolve_lampang_basin_name($item, '');
        $riverName = trim((string)($item['river_name'] ?? ''));
        $river = $basinName !== '' ? $basinName : ($riverName !== '' ? $riverName : '-');

        $tumbon = trim((string)($item['geocode']['tumbon_name']['th'] ?? ''));
        $amphoeRaw = trim((string)($item['geocode']['amphoe_name']['th'] ?? ''));
        $province = trim((string)($item['geocode']['province_name']['th'] ?? 'ลำปาง'));
        $amphoeClean = format_lampang_amphoe($amphoeRaw);
        $amphoeOut = $amphoeClean !== '' ? $amphoeClean : $province;

        $wlCurrent = parse_float_or_null($item['waterlevel_msl'] ?? null);
        $wlPrev = parse_float_or_null($item['waterlevel_msl_previous'] ?? null);
        $minBank = parse_float_or_null($item['station']['min_bank'] ?? ($item['station']['left_bank'] ?? null));

        $bankDiff = parse_float_or_null($item['diff_wl_bank'] ?? null);
        if ($bankDiff === null && $minBank !== null && $wlCurrent !== null) {
            $bankDiff = round($minBank - $wlCurrent, 2);
        } elseif ($bankDiff !== null && $minBank !== null && $wlCurrent !== null) {
            $bankDiff = round($minBank - $wlCurrent, 2);
        }

        $trend = 'คงที่';
        if ($wlCurrent !== null && $wlPrev !== null) {
            $delta = $wlCurrent - $wlPrev;
            if ($delta > 0.01) $trend = 'เพิ่มขึ้น';
            elseif ($delta < -0.01) $trend = 'ลดลง';
        }

        $sitLevel = (int)($item['situation_level'] ?? 0);
        $storagePct = parse_float_or_null($item['storage_percent'] ?? null);

        // Match ThaiWater WL SCALE + lampang.thaiwater.net/wl + historical DB values
        $status = 'น้ำปกติ';
        if ($wlCurrent === null && $sitLevel === 0) {
            $status = 'ไม่มีข้อมูล';
        } elseif (($bankDiff !== null && $bankDiff <= 0) || $sitLevel === 5 || ($storagePct !== null && $storagePct > 100)) {
            $status = 'น้ำล้นตลิ่ง';
        } elseif ($sitLevel === 4 || ($sitLevel === 0 && $storagePct !== null && $storagePct > 70)) {
            $status = 'น้ำมาก';
        } elseif ($sitLevel === 1 || ($sitLevel === 0 && $storagePct !== null && $storagePct <= 10)) {
            $status = 'น้ำน้อยวิกฤต';
        } elseif ($sitLevel === 2 || ($sitLevel === 0 && $storagePct !== null && $storagePct <= 30)) {
            $status = 'น้ำน้อย';
        }

        $subKey = "{$tumbon}_{$amphoeClean}";
        $currentRain = null;
        if (isset($rain24Result['subdistrictRainAvg'][$subKey])) {
            $currentRain = round($rain24Result['subdistrictRainAvg'][$subKey], 2);
        } elseif ($amphoeClean !== '' && isset($rain24Result['districtRainAvg'][$amphoeClean])) {
            $currentRain = round($rain24Result['districtRainAvg'][$amphoeClean], 2);
        }

        // Legacy slot `forecast_rain_24h_mm` holds 3-day accumulated rainfall from rain3d API
        $forecastRain3d = null;
        if (isset($rain3dResult['subdistrictRain3dAvg'][$subKey])) {
            $forecastRain3d = $rain3dResult['subdistrictRain3dAvg'][$subKey];
        } elseif ($amphoeClean !== '' && isset($rain3dResult['districtRain3dAvg'][$amphoeClean])) {
            $forecastRain3d = $rain3dResult['districtRain3dAvg'][$amphoeClean];
        }

        $riskLevel = $currentRain === null ? 'ไม่มีข้อมูลฝน' : 'ปกติ';
        if ($currentRain !== null) {
            if ($currentRain > 90) $riskLevel = 'วิกฤตสีแดง';
            elseif ($currentRain > 35) $riskLevel = 'เฝ้าระวัง';
        }

        $dtRaw = trim((string)($item['waterlevel_datetime'] ?? ''));
        $observations[] = [
            'station' => $stationName,
            'datetime' => $dtRaw,
            'ts' => parse_upstream_datetime($dtRaw),
            'value' => $wlCurrent
        ];

        $rows[] = [
            'station_name'          => mb_substr($stationName, 0, 150),
            'river'                 => mb_substr($river, 0, 100),
            'amphoe'                => mb_substr($amphoeOut, 0, 100),
            'province'              => mb_substr($province, 0, 50),
            'current_water_level_m' => $wlCurrent,
            'left_bank_level_m'     => $minBank,
            'bank_difference_m'     => $bankDiff,
            'trend'                 => $trend,
            'status'                => $status,
            'current_rain_mm'       => $currentRain,
            'forecast_rain_24h_mm'  => $forecastRain3d,
            'risk_level'            => $riskLevel
        ];
    }

    return [
        'rows' => $rows,
        'observations' => $observations
    ];
}

/**
 * 3. Transform ThaiWater30 provinces/dam?province_code=52 JSON (36 dams in Lampang).
 *
 * @return array{rows:array, observations:array}
 */
function transform_drought_items(array $json, ?int $nowTs = null): array {
    if ($nowTs === null) $nowTs = time();
    $data = $json['data'] ?? [];
    $thaiDate = transform_thai_date($nowTs);

    $rows = [];
    $seenDams = [];
    $observations = [];

    foreach (($data['dam_daily'] ?? []) as $item) {
        $pc = (string)($item['geocode']['province_code'] ?? '');
        $pn = (string)($item['geocode']['province_name']['th'] ?? '');
        if ($pc !== '52' && mb_strpos($pn, 'ลำปาง') === false) continue;

        $rawName = trim((string)($item['dam']['dam_name']['th'] ?? ''));
        if ($rawName === '') continue;
        $damName = (mb_strpos($rawName, 'อ่าง') === 0) ? $rawName : 'อ่าง' . $rawName;
        if (isset($seenDams[$damName])) continue;
        $seenDams[$damName] = true;

        $pctVal = parse_float_or_null($item['dam_storage_percent'] ?? null);
        $dtRaw = trim((string)($item['dam_date'] ?? ''));
        $observations[] = [
            'station' => $damName,
            'datetime' => $dtRaw,
            'ts' => parse_upstream_datetime($dtRaw),
            'value' => parse_float_or_null($item['dam_storage'] ?? null)
        ];

        $rows[] = [
            'record_date'        => $thaiDate,
            'dam_type'           => 'อ่างขนาดใหญ่',
            'dam_name'           => mb_substr($damName, 0, 100),
            'capacity_m_cum'     => parse_float_or_null($item['dam']['normal_storage'] ?? ($item['dam_storage_cap'] ?? null)),
            'inflow_m_cum'       => parse_float_or_null($item['dam_inflow'] ?? null),
            'water_volume_m_cum' => parse_float_or_null($item['dam_storage'] ?? null),
            'water_percent'      => $pctVal !== null ? round($pctVal) . '%' : '-',
            'usable_water_m_cum' => parse_float_or_null($item['dam_uses_water'] ?? null),
            'discharge_m_cum'    => parse_float_or_null($item['dam_released'] ?? null)
        ];
    }

    foreach (($data['dam_medium'] ?? []) as $item) {
        $pc = (string)($item['geocode']['province_code'] ?? '');
        $pn = (string)($item['geocode']['province_name']['th'] ?? '');
        if ($pc !== '52' && mb_strpos($pn, 'ลำปาง') === false) continue;

        $damName = trim((string)($item['dam']['dam_name']['th'] ?? ''));
        if ($damName === '' || $damName === 'แม่มอก' || isset($seenDams[$damName])) continue;

        $vol = parse_float_or_null($item['dam_storage'] ?? null);
        $pctVal = parse_float_or_null($item['dam_storage_percent'] ?? null);
        if ($vol === null && $pctVal === null) continue;

        $seenDams[$damName] = true;
        $dtRaw = trim((string)($item['dam_date'] ?? ''));
        $observations[] = [
            'station' => $damName,
            'datetime' => $dtRaw,
            'ts' => parse_upstream_datetime($dtRaw),
            'value' => $vol
        ];

        $rows[] = [
            'record_date'        => $thaiDate,
            'dam_type'           => 'อ่างขนาดกลาง',
            'dam_name'           => mb_substr($damName, 0, 100),
            'capacity_m_cum'     => parse_float_or_null($item['dam']['normal_storage'] ?? null),
            'inflow_m_cum'       => parse_float_or_null($item['dam_inflow'] ?? null),
            'water_volume_m_cum' => $vol,
            'water_percent'      => $pctVal !== null ? round($pctVal) . '%' : '-',
            'usable_water_m_cum' => parse_float_or_null($item['dam_uses_water'] ?? null),
            'discharge_m_cum'    => parse_float_or_null($item['dam_released'] ?? null)
        ];
    }

    foreach (($data['dam_small_tele'] ?? []) as $item) {
        $pc = (string)($item['geocode']['province_code'] ?? '');
        $pn = (string)($item['geocode']['province_name']['th'] ?? '');
        if ($pc !== '52' && mb_strpos($pn, 'ลำปาง') === false) continue;

        $damName = trim((string)($item['dam']['smalldam_name']['th'] ?? ($item['dam']['dam_name']['th'] ?? '')));
        if ($damName === '' || isset($seenDams[$damName])) continue;

        $vol = parse_float_or_null($item['volume'] ?? ($item['dam_storage'] ?? null));
        $pctVal = parse_float_or_null($item['percent_storage'] ?? ($item['dam_storage_percent'] ?? null));
        if ($vol === null && $pctVal === null) continue;

        $seenDams[$damName] = true;
        $dtRaw = trim((string)($item['smalldam_datetime'] ?? ''));
        $observations[] = [
            'station' => $damName,
            'datetime' => $dtRaw,
            'ts' => parse_upstream_datetime($dtRaw),
            'value' => $vol
        ];

        $rows[] = [
            'record_date'        => $thaiDate,
            'dam_type'           => 'อ่างขนาดเล็ก',
            'dam_name'           => mb_substr($damName, 0, 100),
            'capacity_m_cum'     => parse_float_or_null($item['dam']['normal_storage'] ?? ($item['dam_storage_cap'] ?? null)),
            'inflow_m_cum'       => null,
            'water_volume_m_cum' => $vol,
            'water_percent'      => $pctVal !== null ? round($pctVal) . '%' : '-',
            'usable_water_m_cum' => null,
            'discharge_m_cum'    => null
        ];
    }

    return [
        'rows' => $rows,
        'observations' => $observations
    ];
}

/**
 * 4. Transform ThaiWater30 public/thaiwater/weather JSON for PM 2.5 (province_code=52).
 * Keeps pm25_avg_24h strictly null when station does not report a 24h average.
 *
 * @return array{rows:array, observations:array}
 */
function transform_pm25_items(array $json, ?int $nowTs = null): array {
    if ($nowTs === null) $nowTs = time();
    $items = $json['pm25']['data'] ?? [];
    $thaiDate = transform_thai_date($nowTs);

    $rows = [];
    $seenStations = [];
    $observations = [];

    foreach ($items as $item) {
        $pc = (string)($item['geocode']['province_code'] ?? '');
        $pn = (string)($item['geocode']['province_name']['th'] ?? '');
        if ($pc !== '52' && mb_strpos($pn, 'ลำปาง') === false) continue;

        $stationName = trim((string)($item['station']['tele_station_name']['th'] ?? ''));
        if ($stationName === '' || isset($seenStations[$stationName])) continue;
        $seenStations[$stationName] = true;

        $tambon = trim((string)($item['geocode']['tumbon_name']['th'] ?? ''));
        $amphoeRaw = trim((string)($item['geocode']['amphoe_name']['th'] ?? ''));
        $amphoe = format_lampang_amphoe($amphoeRaw);
        if ($amphoe === '') $amphoe = 'อำเภอเมืองลำปาง';

        $dtRaw = trim((string)($item['pm25_datetime'] ?? ''));
        $timeLabel = (strlen($dtRaw) >= 16) ? substr($dtRaw, 11, 5) . ' น.' : date('H:i', $nowTs) . ' น.';

        $pmVal = parse_float_or_null($item['pm25_value'] ?? null);
        // Faithfully preserve null if upstream API does not provide a 24h rolling average
        $pmAvg = parse_float_or_null($item['pm25_avg_24h'] ?? null);
        if ($pmVal === null) continue;

        $status = 'ไม่ทราบค่า';
        if ($pmVal <= 15.0) $status = 'ดีมาก';
        elseif ($pmVal <= 25.0) $status = 'ดี';
        elseif ($pmVal <= 37.5) $status = 'ปานกลาง';
        elseif ($pmVal <= 75.0) $status = 'เริ่มมีผลต่อสุขภาพ';
        else $status = 'มีผลกระทบต่อสุขภาพ';

        $observations[] = [
            'station' => $stationName,
            'datetime' => $dtRaw,
            'ts' => parse_upstream_datetime($dtRaw),
            'value' => $pmVal
        ];

        $rows[] = [
            'record_date'        => $thaiDate,
            'station_name'       => mb_substr($stationName, 0, 150),
            'tambon'             => mb_substr($tambon, 0, 100),
            'amphoe'             => mb_substr($amphoe, 0, 100),
            'province'           => 'ลำปาง',
            'time_label'         => mb_substr($timeLabel, 0, 50),
            'pm25_value'         => $pmVal,
            'pm25_avg_24h'       => $pmAvg,
            'air_quality_status' => $status
        ];
    }

    return [
        'rows' => $rows,
        'observations' => $observations
    ];
}

const TRAFFY_SCOPE_START   = '2026-09-01 00:00:00'; // 1 กันยายน 2569
const TRAFFY_SCOPE_END     = '2027-09-30 23:59:59'; // 30 กันยายน 2570
const LAMPANG_PAO_GROUP_ID = '19022';               // รหัสองค์กร อบจ.ลำปาง บน Traffy Fondue

/**
 * Parse ISO UTC (with microseconds), Postgres UTC (+00), MySQL datetime, or Thai date string to float Unix epoch.
 */
function parse_traffy_float_epoch(string $raw): ?float {
    $clean = trim($raw);
    if ($clean === '') return null;

    // Match ISO / Postgres timestamp with optional fractional seconds & timezone (e.g. 2026-09-28T03:55:59.948341Z or 2026-09-28 03:55:59.948341+00)
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[T\s](\d{2}:\d{2}:\d{2})(?:\.(\d+))?(Z|[+\-]\d{2}(?::?\d{2})?)?$/i', $clean, $m)) {
        $dtPart = $m[1] . ' ' . $m[2];
        $frac   = isset($m[3]) && $m[3] !== '' ? (float)('0.' . substr($m[3], 0, 6)) : 0.0;
        $tzRaw  = isset($m[4]) ? strtoupper($m[4]) : '';
        if ($tzRaw === 'Z' || $tzRaw === '+00' || $tzRaw === '+00:00' || $tzRaw === '+0000') {
            $dtObj = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dtPart, new DateTimeZone('UTC'));
            if ($dtObj !== false) {
                return (float)$dtObj->getTimestamp() + $frac;
            }
        } elseif ($tzRaw !== '') {
            $normTz = (strlen($tzRaw) === 3) ? ($tzRaw . ':00') : $tzRaw;
            $ts = strtotime($dtPart . $normTz);
            if ($ts !== false) return (float)$ts + $frac;
        } else {
            $dtObj = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dtPart, new DateTimeZone('Asia/Bangkok'));
            if ($dtObj !== false) {
                return (float)$dtObj->getTimestamp() + $frac;
            }
        }
    }

    $intTs = parse_traffy_ticket_datetime($clean);
    return $intTs !== null ? (float)$intTs : null;
}

/**
 * Parse Thai or ISO ticket_datetime string (e.g. "พฤหัส 10 ก.ย. 69 14:56 น." or "2026-11-18 09:04:00") to Unix timestamp.
 */
function parse_traffy_ticket_datetime(string $raw): ?int {
    $clean = trim($raw);
    if ($clean === '') return null;

    // Standard ISO / MySQL datetime (e.g. 2026-09-10 14:56:00 or 2026-11-18T09:04:00+07:00)
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $clean)) {
        $norm = preg_replace('/([+-]\d{2})$/', '$1:00', $clean);
        $ts = strtotime($norm);
        return ($ts !== false) ? $ts : null;
    }

    $thAbbr = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    $thFull = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];
    $parts = preg_split('/\s+/u', $clean) ?: [];

    $dayIdx = -1;
    foreach ($parts as $idx => $p) {
        if (preg_match('/^\d{1,2}$/', $p)) {
            $dayIdx = $idx;
            break;
        }
    }
    if ($dayIdx === -1 || $dayIdx + 2 >= count($parts)) return null;

    $day = (int)$parts[$dayIdx];
    $monthStr = $parts[$dayIdx + 1];
    $yearStr  = $parts[$dayIdx + 2];

    $month = 0;
    for ($i = 0; $i < 12; $i++) {
        if (mb_strpos($monthStr, $thAbbr[$i]) !== false || mb_strpos($monthStr, $thFull[$i]) !== false) {
            $month = $i + 1;
            break;
        }
    }
    if ($month === 0 || !is_numeric($yearStr)) return null;

    $year = (int)$yearStr;
    if ($year < 100) {
        $year = ($year > 40) ? (2500 + $year) : (2000 + $year);
    }
    if ($year > 2400) {
        $year -= 543;
    }

    $hour = 0;
    $minute = 0;
    foreach ($parts as $p) {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $p, $tm)) {
            $hour = (int)$tm[1];
            $minute = (int)$tm[2];
            break;
        }
    }

    $ts = mktime($hour, $minute, 0, $month, $day, $year);
    return ($ts !== false) ? $ts : null;
}

/**
 * Format duration seconds into exact Traffy Fondue Thai elapsed text (e.g. "12 วัน 17 ชม. 9 นาที 45 วินาที").
 */
function format_traffy_thai_duration(int $seconds): string {
    if ($seconds < 0) $seconds = 0;
    $days = intdiv($seconds, 86400);
    $rem  = $seconds % 86400;
    $hrs  = intdiv($rem, 3600);
    $rem  = $rem % 3600;
    $mins = intdiv($rem, 60);
    $secs = $rem % 60;

    $parts = [];
    if ($days > 0) $parts[] = "{$days} วัน";
    if ($days > 0 || $hrs > 0) $parts[] = "{$hrs} ชม.";
    if ($days > 0 || $hrs > 0 || $mins > 0) $parts[] = "{$mins} นาที";
    $parts[] = "{$secs} วินาที";
    return implode(' ', $parts);
}

/**
 * Format Unix timestamp in Asia/Bangkok as Traffy Thai short datetime (e.g. "จ. 28 ก.ย. 69 10:55 น.").
 */
function format_traffy_thai_short_dt(int $ts): string {
    if ($ts <= 0) return '-';
    $daysShort = ['อา.', 'จ.', 'อ.', 'พ.', 'พฤ.', 'ศ.', 'ส.'];
    $monthsShort = [1 => 'ม.ค.', 2 => 'ก.พ.', 3 => 'มี.ค.', 4 => 'เม.ย.', 5 => 'พ.ค.', 6 => 'มิ.ย.', 7 => 'ก.ค.', 8 => 'ส.ค.', 9 => 'ก.ย.', 10 => 'ต.ค.', 11 => 'พ.ย.', 12 => 'ธ.ค.'];
    $dow = $daysShort[(int)date('w', $ts)] ?? '';
    $d   = (int)date('j', $ts);
    $mo  = $monthsShort[(int)date('n', $ts)] ?? '';
    $yr2 = ((int)date('Y', $ts) + 543) % 100;
    $hm  = date('H:i', $ts);
    return "{$dow} {$d} {$mo} {$yr2} {$hm} น.";
}

/**
 * Strictly verify whether a timeline event's acting organization is Lampang PAO (อบจ.ลำปาง).
 * Never matches mere mentions inside notes or other local municipalities/อบต.
 */
function is_lampang_pao_org_label(string $agencyName, ?string $groupId = null): bool {
    $gid = trim((string)$groupId);
    if ($gid !== '') {
        return $gid === LAMPANG_PAO_GROUP_ID;
    }
    $clean = trim($agencyName);
    if ($clean === '') return false;
    // Reject if the acting org is another municipality / SAO / central hotline
    if (mb_strpos($clean, 'อบต.') !== false || mb_strpos($clean, 'เทศบาล') !== false || mb_strpos($clean, '1111') !== false || mb_strpos($clean, 'แขวงทางหลวง') !== false) {
        if ($clean !== 'อบจ.ลำปาง' && $clean !== 'องค์การบริหารส่วนจังหวัดลำปาง') {
            return false;
        }
    }
    return (
        $clean === 'อบจ.ลำปาง'
        || $clean === 'องค์การบริหารส่วนจังหวัดลำปาง'
        || mb_strpos($clean, 'อบจ.ลำปาง') !== false
        || mb_strpos($clean, 'องค์การบริหารส่วนจังหวัดลำปาง') !== false
    );
}

/**
 * Extract normalized timeline array from raw_timeline JSON string or decoded array.
 * Supports both PostgREST RPC `fondue_api_fondue_message_timeline_v2` and public `detail-timeline/v1`.
 */
function extract_traffy_raw_timeline_list($rawTimeline): array {
    if (is_string($rawTimeline)) {
        $trimmed = trim($rawTimeline);
        if ($trimmed === '') return [];
        $decoded = json_decode($trimmed, true);
    } elseif (is_array($rawTimeline)) {
        $decoded = $rawTimeline;
    } else {
        return [];
    }
    if (!is_array($decoded)) return [];

    if (isset($decoded['results']['case']['timeline']) && is_array($decoded['results']['case']['timeline'])) {
        return $decoded['results']['case']['timeline'];
    }
    if (isset($decoded['results']) && is_array($decoded['results']) && (empty($decoded['results']) || isset($decoded['results'][0]))) {
        return $decoded['results'];
    }
    if (isset($decoded['timeline']) && is_array($decoded['timeline'])) {
        return $decoded['timeline'];
    }
    if (empty($decoded) || isset($decoded[0])) {
        return $decoded;
    }
    return [];
}

/**
 * Core Single-Source-of-Truth PAO Timeline Analyzer:
 * - Verifies strict ownership: case MUST have a "รับเรื่อง" event performed by "อบจ.ลำปาง" (group_id=19022 / name="อบจ.ลำปาง").
 * - Analyzes chronological timeline events, status transitions, follow-ups, and exact durations in Thai timezone (+07:00).
 * - Evaluates date-window inclusion (`inDateWindow`) against the PAO acceptance / timeline timestamps.
 */
function analyze_pao_traffy_timeline($rawTimeline, ?string $ticketDatetime = null, ?int $windowStartTs = null, ?int $windowEndTs = null): array {
    $rawList = extract_traffy_raw_timeline_list($rawTimeline);
    $normalized = [];

    foreach ($rawList as $idx => $ev) {
        if (!is_array($ev)) continue;

        $rawTs = trim((string)(
            $ev['updated_on']
            ?? $ev['timestamp']
            ?? $ev['datetime']
            ?? $ev['created_at']
            ?? ''
        ));
        $floatEpoch = parse_traffy_float_epoch($rawTs);
        $intTs = $floatEpoch !== null ? (int)floor($floatEpoch) : 0;

        $tlState = trim((string)($ev['tl_state_name'] ?? ($ev['state'] ?? '')));
        $issueStatus = trim((string)($ev['status']['issue_status']['name_th'] ?? ''));
        $orgStatus   = trim((string)($ev['status']['org_status']['name_th'] ?? ''));
        if ($tlState === '') {
            $tlState = $orgStatus !== '' ? $orgStatus : ($issueStatus !== '' ? $issueStatus : 'อัปเดตสถานะ');
        }

        $groupId = '';
        if (isset($ev['tl_manage_by_group_id']) && $ev['tl_manage_by_group_id'] !== null && $ev['tl_manage_by_group_id'] !== '') {
            $groupId = trim((string)$ev['tl_manage_by_group_id']);
        }

        $agencyName = '';
        if (isset($ev['tl_manage_by_group']) && is_array($ev['tl_manage_by_group']) && !empty($ev['tl_manage_by_group']['name'])) {
            $agencyName = trim((string)$ev['tl_manage_by_group']['name']);
        } elseif (!empty($ev['org_name'])) {
            $agencyName = trim((string)$ev['org_name']);
        } elseif (!empty($ev['format_org_name'])) {
            $agencyName = trim((string)$ev['format_org_name']);
        } elseif (!empty($ev['name'])) {
            $agencyName = trim((string)$ev['name']);
        }

        $isPaoActor = is_lampang_pao_org_label($agencyName, $groupId !== '' ? $groupId : null);
        if ($isPaoActor && $agencyName === '') {
            $agencyName = 'อบจ.ลำปาง';
        }

        $note = empty($ev['is_hidden_note']) ? trim((string)($ev['note'] ?? ($ev['description'] ?? ''))) : '';
        $photoCandidate = empty($ev['is_hidden_photo'])
            ? trim((string)($ev['file_url'] ?? ($ev['photo'] ?? '')))
            : '';

        $evId = isset($ev['id']) && is_numeric($ev['id']) ? (int)$ev['id'] : $idx;

        $normalized[] = [
            'evId'        => $evId,
            'origIdx'     => $idx,
            'floatEpoch'  => $floatEpoch ?? 0.0,
            'ts'          => $intTs,
            'timestamp'   => $intTs > 0 ? date('Y-m-d H:i:s', $intTs) : $rawTs,
            'thaiDt'      => $intTs > 0 ? format_traffy_thai_short_dt($intTs) : $rawTs,
            'state'       => $tlState,
            'issueStatus' => $issueStatus,
            'orgStatus'   => $orgStatus,
            'groupId'     => $groupId,
            'agencyName'  => $agencyName,
            'isPaoActor'  => $isPaoActor,
            'isReporter'  => (!$isPaoActor && $agencyName === ''),
            'note'        => $note,
            'photoUrl'    => $photoCandidate,
            'mediaType'   => (int)($ev['media_type'] ?? 0),
        ];
    }

    // Sort chronologically ascending (oldest -> newest)
    usort($normalized, function (array $a, array $b): int {
        if (abs($a['floatEpoch'] - $b['floatEpoch']) > 0.000001) {
            return ($a['floatEpoch'] < $b['floatEpoch']) ? -1 : 1;
        }
        return $a['evId'] <=> $b['evId'];
    });

    $fallbackReportFloat = $ticketDatetime !== null ? parse_traffy_float_epoch($ticketDatetime) : null;
    $firstReportFloat = !empty($normalized) && $normalized[0]['floatEpoch'] > 0
        ? $normalized[0]['floatEpoch']
        : ($fallbackReportFloat ?? 0.0);
    $firstReportTs = $firstReportFloat > 0 ? (int)floor($firstReportFloat) : 0;

    $isPaoAccepted = false;
    $paoAcceptedFloat = null;
    $paoAcceptedTs = null;
    $paoCompletedFloat = null;
    $paoCompletedTs = null;
    $latestPaoTs = null;
    $effectiveState = 'รอรับเรื่อง';
    $followUpCount = 0;
    $hasFollowUpAfterAccept = false;
    $lastActionWasFollowUp = false;

    $enrichedEvents = [];
    $prevFloat = null;

    foreach ($normalized as $i => $ev) {
        $elapsedFromReportSec = ($i > 0 && $firstReportFloat > 0 && $ev['floatEpoch'] >= $firstReportFloat)
            ? (int)floor($ev['floatEpoch'] - $firstReportFloat)
            : null;
        $elapsedFromPrevSec = ($i > 0 && $prevFloat !== null && $ev['floatEpoch'] >= $prevFloat)
            ? (int)floor($ev['floatEpoch'] - $prevFloat)
            : null;
        if ($ev['floatEpoch'] > 0) {
            $prevFloat = $ev['floatEpoch'];
        }

        $st = $ev['state'];
        $isFollow = (mb_strpos($st, 'ติดตาม') !== false);
        $isForward = (mb_strpos($st, 'ส่งต่อ') !== false);
        $isAccept = (
            (mb_strpos($st, 'รับเรื่อง') !== false && mb_strpos($st, 'รอรับเรื่อง') === false)
            || ($ev['orgStatus'] === 'รับเรื่อง')
        );
        $isInProg = (mb_strpos($st, 'กำลังดำเนินการ') !== false);
        $isDone = (mb_strpos($st, 'เสร็จสิ้น') !== false && mb_strpos($st, 'ยกเลิก') === false);
        $isCancel = (mb_strpos($st, 'ยกเลิก') !== false || mb_strpos($st, 'ไม่เกี่ยวข้อง') !== false);

        if ($isFollow) {
            $followUpCount++;
            if ($isPaoAccepted) {
                $hasFollowUpAfterAccept = true;
                $lastActionWasFollowUp = true;
            }
        }

        if ($ev['isPaoActor']) {
            if ($ev['ts'] > 0) {
                $latestPaoTs = $ev['ts'];
            }
            if ($isAccept) {
                if (!$isPaoAccepted) {
                    $isPaoAccepted = true;
                    $paoAcceptedFloat = $ev['floatEpoch'] > 0 ? $ev['floatEpoch'] : null;
                    $paoAcceptedTs = $ev['ts'] > 0 ? $ev['ts'] : null;
                }
                if ($effectiveState !== 'เสร็จสิ้น') {
                    $effectiveState = 'รับเรื่อง';
                }
                $lastActionWasFollowUp = false;
            } elseif ($isPaoAccepted) {
                if ($isDone) {
                    $effectiveState = 'เสร็จสิ้น';
                    $paoCompletedFloat = $ev['floatEpoch'] > 0 ? $ev['floatEpoch'] : $paoCompletedFloat;
                    $paoCompletedTs = $ev['ts'] > 0 ? $ev['ts'] : $paoCompletedTs;
                    $lastActionWasFollowUp = false;
                } elseif ($isInProg && $effectiveState !== 'เสร็จสิ้น') {
                    $effectiveState = 'กำลังดำเนินการ';
                    $lastActionWasFollowUp = false;
                } elseif ($isForward && $effectiveState !== 'เสร็จสิ้น') {
                    $effectiveState = 'ส่งต่อประสานงาน';
                    $lastActionWasFollowUp = false;
                } elseif ($isCancel && $effectiveState !== 'เสร็จสิ้น') {
                    $effectiveState = 'ไม่เกี่ยวข้อง';
                    $lastActionWasFollowUp = false;
                }
            }
        } elseif ($isPaoAccepted && $isDone && $effectiveState === 'ส่งต่อประสานงาน') {
            // Co-agency completed after PAO accepted and coordinated
            $effectiveState = 'เสร็จสิ้น';
            $paoCompletedFloat = $ev['floatEpoch'] > 0 ? $ev['floatEpoch'] : $paoCompletedFloat;
            $paoCompletedTs = $ev['ts'] > 0 ? $ev['ts'] : $paoCompletedTs;
            $lastActionWasFollowUp = false;
        }

        $pillTone = 'reported';
        if ($isDone) $pillTone = 'completed';
        elseif ($isFollow) $pillTone = 'followup';
        elseif ($isAccept || $isInProg) $pillTone = 'accepted';
        elseif ($isForward) $pillTone = 'forwarded';
        elseif ($isCancel) $pillTone = 'cancelled';

        $ev['pillTone'] = $pillTone;
        $ev['actorHeadline'] = $ev['isPaoActor']
            ? 'โดย อบจ.ลำปาง'
            : ($ev['agencyName'] !== '' ? ('โดย ' . $ev['agencyName']) : '');
        $ev['actorFooterPublic'] = $ev['isPaoActor']
            ? 'โดย เจ้าหน้าที่ (อบจ.ลำปาง)'
            : ($ev['agencyName'] !== '' ? ('โดย เจ้าหน้าที่ (' . $ev['agencyName'] . ')') : 'โดย ผู้แจ้ง');
        $ev['elapsedFromReportSec']  = $elapsedFromReportSec;
        $ev['elapsedFromReportText'] = $elapsedFromReportSec !== null ? ('หลังแจ้ง ' . format_traffy_thai_duration($elapsedFromReportSec)) : null;
        $ev['elapsedFromPrevSec']    = $elapsedFromPrevSec;
        $ev['elapsedFromPrevText']   = $elapsedFromPrevSec !== null ? ('หลังสถานะก่อนหน้า ' . format_traffy_thai_duration($elapsedFromPrevSec)) : null;

        $enrichedEvents[] = $ev;
    }

    $responseSeconds = ($isPaoAccepted && $paoAcceptedFloat !== null && $firstReportFloat > 0 && $paoAcceptedFloat >= $firstReportFloat)
        ? (int)floor($paoAcceptedFloat - $firstReportFloat)
        : null;
    $resolutionSeconds = ($isPaoAccepted && $paoCompletedFloat !== null && $paoAcceptedFloat !== null && $paoCompletedFloat >= $paoAcceptedFloat)
        ? (int)floor($paoCompletedFloat - $paoAcceptedFloat)
        : null;
    $totalSecondsToDone = ($isPaoAccepted && $paoCompletedFloat !== null && $firstReportFloat > 0 && $paoCompletedFloat >= $firstReportFloat)
        ? (int)floor($paoCompletedFloat - $firstReportFloat)
        : null;

    // Evaluate date window against PAO acceptance timestamp (or timeline event inside window)
    $inDateWindow = true;
    if ($windowStartTs !== null || $windowEndTs !== null) {
        $refTs = $paoAcceptedTs ?? $firstReportTs;
        if ($refTs <= 0) {
            $inDateWindow = false;
        } else {
            if ($windowStartTs !== null && $refTs < $windowStartTs) $inDateWindow = false;
            if ($windowEndTs !== null && $refTs > $windowEndTs) $inDateWindow = false;
        }
    }

    $agencyStatus = 'ไม่อยู่ในเกณฑ์รับเรื่องโดย อบจ.ลำปาง';
    if ($isPaoAccepted) {
        if ($effectiveState === 'เสร็จสิ้น') {
            $agencyStatus = 'งานที่ อบจ.ดำเนินการเสร็จ';
        } elseif ($effectiveState === 'ส่งต่อประสานงาน') {
            $agencyStatus = 'งานที่ อบจ.รับเรื่องแล้วส่งต่อ';
        } else {
            $agencyStatus = 'งานที่ อบจ.รับเรื่องดำเนินการ';
        }
    }

    $latestEventTs = !empty($enrichedEvents) ? end($enrichedEvents)['ts'] : $firstReportTs;
    $latestEvObj = !empty($enrichedEvents) ? end($enrichedEvents) : null;

    // Extract Before (initial report) and After (completed) photos for Before/After Impact Showcase
    $beforePhotoUrl = null;
    $afterPhotoUrl = null;
    foreach ($enrichedEvents as $evItem) {
        $pUrl = trim((string)($evItem['photoUrl'] ?? ''));
        if ($pUrl === '' || preg_match('/\.(mp4|mov|webm)$/i', $pUrl)) continue;
        if ($beforePhotoUrl === null && ($evItem['pillTone'] === 'reported' || $evItem['isReporter'])) {
            $beforePhotoUrl = $pUrl;
        }
        if ($evItem['pillTone'] === 'completed') {
            $afterPhotoUrl = $pUrl;
        }
    }

    return [
        'hasTimeline'            => !empty($enrichedEvents),
        'isPaoAccepted'          => $isPaoAccepted,
        'inDateWindow'           => $inDateWindow,
        'effectiveState'         => $isPaoAccepted ? $effectiveState : ($effectiveState ?: 'รอรับเรื่อง'),
        'statusBucket'           => ($isPaoAccepted && $effectiveState === 'เสร็จสิ้น') ? 'done' : ($isPaoAccepted ? 'inprogress' : 'excluded'),
        'agencyStatus'           => $agencyStatus,
        'reportedAtTs'           => $firstReportTs > 0 ? $firstReportTs : null,
        'reportedAt'             => $firstReportTs > 0 ? date('Y-m-d H:i:s', $firstReportTs) : null,
        'reportedThaiDt'         => $firstReportTs > 0 ? format_traffy_thai_short_dt($firstReportTs) : null,
        'paoAcceptedTs'          => $paoAcceptedTs,
        'paoAcceptedAt'          => $paoAcceptedTs ? date('Y-m-d H:i:s', $paoAcceptedTs) : null,
        'paoAcceptedThaiDt'      => $paoAcceptedTs ? format_traffy_thai_short_dt($paoAcceptedTs) : null,
        'paoCompletedTs'         => $paoCompletedTs,
        'paoCompletedAt'         => $paoCompletedTs ? date('Y-m-d H:i:s', $paoCompletedTs) : null,
        'paoCompletedThaiDt'     => $paoCompletedTs ? format_traffy_thai_short_dt($paoCompletedTs) : null,
        'latestPaoTs'            => $latestPaoTs,
        'latestEventTs'          => $latestEventTs > 0 ? $latestEventTs : null,
        'latestEventTitle'       => is_array($latestEvObj) ? (string)($latestEvObj['state'] ?? '') : null,
        'latestEventThaiDt'      => is_array($latestEvObj) ? ($latestEvObj['thaiDt'] ?? null) : null,
        'latestEventActor'       => is_array($latestEvObj) ? (string)($latestEvObj['actorHeadline'] ?? '') : null,
        'latestEventNote'        => is_array($latestEvObj) ? (string)($latestEvObj['note'] ?? '') : null,
        'beforePhotoUrl'         => $beforePhotoUrl,
        'afterPhotoUrl'          => $afterPhotoUrl,
        'responseSeconds'        => $responseSeconds,
        'responseDurationText'   => $responseSeconds !== null ? format_traffy_thai_duration($responseSeconds) : null,
        'resolutionSeconds'      => $resolutionSeconds,
        'resolutionDurationText' => $resolutionSeconds !== null ? format_traffy_thai_duration($resolutionSeconds) : null,
        'totalDoneSeconds'       => $totalSecondsToDone,
        'totalDoneDurationText'  => $totalSecondsToDone !== null ? format_traffy_thai_duration($totalSecondsToDone) : null,
        'followUpCount'          => $followUpCount,
        'hasFollowUpAfterAccept' => $hasFollowUpAfterAccept,
        'needsUrgentFollowUp'    => ($isPaoAccepted && $effectiveState !== 'เสร็จสิ้น' && $lastActionWasFollowUp),
        'events'                 => $enrichedEvents,
    ];
}

/**
 * Return 1 if ticket_datetime falls within the target fiscal window (1 Sep 2026 - 30 Sep 2027), else 0.
 */
function is_traffy_ticket_in_scope(string $ticketDatetime): int {
    $ts = parse_traffy_ticket_datetime($ticketDatetime);
    if ($ts === null) return 0;
    $startTs = strtotime(TRAFFY_SCOPE_START);
    $endTs   = strtotime(TRAFFY_SCOPE_END);
    return ($ts >= $startTs && $ts <= $endTs) ? 1 : 0;
}

/**
 * Compute Lampang PAO agency classification, prioritizing verified raw_timeline when available.
 */
function compute_traffy_agency_status(string $orgName, string $stateName, $rawTimeline = null, ?string $ticketDatetime = null): string {
    if ($rawTimeline !== null && $rawTimeline !== '') {
        $tlAnalysis = analyze_pao_traffy_timeline($rawTimeline, $ticketDatetime);
        if ($tlAnalysis['hasTimeline']) {
            if ($tlAnalysis['isPaoAccepted']) {
                return $tlAnalysis['agencyStatus'];
            }
            return 'ไม่ได้รับเรื่องโดย อบจ.ลำปาง';
        }
    }
    $isPao = (mb_strpos($orgName, 'อบจ.ลำปาง') !== false || mb_strpos($orgName, 'องค์การบริหารส่วนจังหวัดลำปาง') !== false);
    if (mb_strpos($stateName, 'รอรับเรื่อง') !== false) {
        return $isPao ? 'งานรอรับเรื่องร้องเรียน' : 'หน่วยงานอื่นรอรับเรื่อง';
    }
    if (mb_strpos($stateName, 'ส่งต่อ') !== false) {
        return $isPao ? 'งานส่งต่อ' : 'ส่งต่อให้หน่วยงานอื่นดำเนินการ';
    }
    if (mb_strpos($stateName, 'เสร็จสิ้น') !== false) {
        return $isPao ? 'งานที่ อบจ.ดำเนินการเสร็จ' : 'หน่วยงานอื่นดำเนินการเสร็จ';
    }
    if (mb_strpos($stateName, 'รับเรื่อง') !== false || mb_strpos($stateName, 'กำลังดำเนินการ') !== false || mb_strpos($stateName, 'ถูกติดตาม') !== false || mb_strpos($stateName, 'ติดตาม') !== false) {
        return $isPao ? 'งานที่ อบจ.รับเรื่องดำเนินการ' : 'หน่วยงานอื่นกำลังดำเนินการ';
    }
    if (mb_strpos($stateName, 'รับมอบ') !== false) {
        return $isPao ? 'สถานะรับมอบจากหน่วยงานอื่นๆ' : 'สถานะที่หน่วยงานรับมอบจาก อบจ.ลำปาง';
    }
    return $isPao ? 'งานที่เป็นสถานะอื่นๆ' : 'สถานะอื่นๆ ของหน่วยงาน';
}

/**
 * 5. Transform Traffy GeoJSON (features[]) OR PostgREST feed rows ([...]) into normalized complaints.
 */
function transform_traffy_complaints(array $json, int $limit = 60, bool $onlyInScope = false): array {
    $isGeoJson = isset($json['features']) && is_array($json['features']);
    $items = $isGeoJson ? $json['features'] : (array_values($json));
    $prepared = [];
    $seenTickets = [];

    foreach ($items as $f) {
        if (!is_array($f)) continue;
        $props = ($isGeoJson && isset($f['properties']) && is_array($f['properties'])) ? $f['properties'] : $f;

        $orgName = '';
        if (!empty($props['org']) && is_array($props['org'])) {
            $orgName = implode(', ', array_filter(array_map('trim', $props['org'])));
        } elseif (!empty($props['org_action']) && is_array($props['org_action'])) {
            $orgName = implode(', ', array_filter(array_map('trim', $props['org_action'])));
        } elseif (!empty($props['fd_reported_tos']) && is_array($props['fd_reported_tos'])) {
            $orgNames = [];
            foreach ($props['fd_reported_tos'] as $oItem) {
                if (is_array($oItem) && !empty($oItem['name'])) $orgNames[] = trim((string)$oItem['name']);
                elseif (is_string($oItem)) $orgNames[] = trim($oItem);
            }
            $orgName = implode(', ', array_filter($orgNames));
        } elseif (!empty($props['org_name'])) {
            $orgName = trim((string)$props['org_name']);
        }
        if ($orgName === '') $orgName = 'อบจ.ลำปาง';

        $province = trim((string)($props['province'] ?? ''));
        $address  = trim((string)($props['address'] ?? ''));
        $district = trim((string)($props['district'] ?? ''));
        $combinedGeo = $province . ' ' . $address . ' ' . $district . ' ' . $orgName;
        if (mb_strpos($combinedGeo, 'ลำปาง') === false) {
            continue;
        }

        $ticketId = trim((string)($props['ticket_id'] ?? ($props['ticket_id_main'] ?? ($props['id'] ?? ''))));
        if ($ticketId === '' || isset($seenTickets[$ticketId])) continue;
        $seenTickets[$ticketId] = true;

        $stateName = trim((string)(
            $props['local_status_name_th']
            ?? $props['issue_status_name_th']
            ?? ($props['status']['issue_status']['name_th'] ?? null)
            ?? $props['state']
            ?? $props['state_name']
            ?? $props['state_type_latest']
            ?? $props['issue_status_name']
            ?? 'รอรับเรื่อง'
        ));
        if ($stateName === '') $stateName = 'รอรับเรื่อง';

        $problemType = 'ทั่วไป';
        if (!empty($props['local_category_name_th'])) {
            $problemType = trim((string)$props['local_category_name_th']);
        } elseif (!empty($props['issue_category_name_th'])) {
            $problemType = trim((string)$props['issue_category_name_th']);
        } elseif (!empty($props['fd_problem_custom_types'][0]['issue_category']['name_th'])) {
            $problemType = trim((string)$props['fd_problem_custom_types'][0]['issue_category']['name_th']);
        } elseif (!empty($props['problem_type_abdul']) && is_array($props['problem_type_abdul'])) {
            $firstType = trim((string)($props['problem_type_abdul'][0] ?? ''));
            if ($firstType !== '') $problemType = $firstType;
        } elseif (!empty($props['issue_category_name'])) {
            $problemType = trim((string)$props['issue_category_name']);
        } elseif (!empty($props['type']) && is_string($props['type'])) {
            $cleanType = trim($props['type'], "{} \t\n\r");
            if ($cleanType !== '') $problemType = explode(',', $cleanType)[0];
        }

        $desc = trim((string)($props['description'] ?? ($props['comment'] ?? '')));
        $photoUrl = trim((string)($props['photo_url'] ?? ($props['after_photo'] ?? ($props['photo'] ?? ($props['photos'][0]['photo'] ?? '')))));
        $rawTsStr = trim((string)($props['timestamp'] ?? ($props['reported_at'] ?? ($props['last_activity'] ?? ''))));
        $parsedTs = parse_traffy_ticket_datetime($rawTsStr);
        $timestampStr = ($parsedTs !== null && preg_match('/^\d{4}-\d{2}-\d{2}T/', $rawTsStr))
            ? date('Y-m-d H:i:s', $parsedTs)
            : $rawTsStr;
        $inScope = is_traffy_ticket_in_scope($timestampStr);
        if ($onlyInScope && $inScope !== 1) {
            continue;
        }
        $stars = (isset($props['star']) && is_numeric($props['star']) && (float)$props['star'] > 0)
            ? '⭐ ' . $props['star']
            : '';
        $fullLoc = $address !== '' ? $address : trim("{$district} {$province}");
        $coords = extract_traffy_coords($f, $props);
        $amphoeResolved = extract_lampang_amphoe_from_text($district . ' ' . $fullLoc);
        if ($amphoeResolved === '' && $coords['lat'] !== null && $coords['lng'] !== null) {
            $geoAmp = resolve_lampang_amphoe_from_coords($coords['lat'], $coords['lng']);
            if ($geoAmp !== null) {
                $amphoeResolved = $geoAmp['amphoe'];
            }
        }
        $tambonResolved = trim((string)($props['subdistrict'] ?? ''));
        if ($tambonResolved === '') {
            $tambonResolved = extract_lampang_tambon_from_text($fullLoc);
        }

        $prepared[] = [
            'ticket_id'               => mb_substr($ticketId, 0, 50),
            'message_id'              => isset($props['message_id']) && is_scalar($props['message_id']) ? trim((string)$props['message_id']) : '',
            'last_activity'           => isset($props['last_activity']) && is_scalar($props['last_activity']) ? trim((string)$props['last_activity']) : '',
            'inprogress_timestamp'    => isset($props['inprogress_timestamp']) && is_scalar($props['inprogress_timestamp']) ? trim((string)$props['inprogress_timestamp']) : '',
            'finished_timestamp'      => isset($props['finished_timestamp']) && is_scalar($props['finished_timestamp']) ? trim((string)$props['finished_timestamp']) : '',
            'count_follow'            => isset($props['count_follow']) && is_numeric($props['count_follow']) ? (int)$props['count_follow'] : null,
            'upstream_timeline_count' => isset($props['timeline_count']) && is_numeric($props['timeline_count']) ? (int)$props['timeline_count'] : null,
            'state_name'              => mb_substr($stateName, 0, 100),
            'problem_type'            => mb_substr($problemType, 0, 150),
            'description'             => $desc,
            'photo_url'               => $photoUrl,
            'location'                => $fullLoc,
            'latitude'                => $coords['lat'],
            'longitude'               => $coords['lng'],
            'amphoe'                  => $amphoeResolved !== '' ? mb_substr($amphoeResolved, 0, 80) : null,
            'tambon'                  => $tambonResolved !== '' ? mb_substr($tambonResolved, 0, 80) : null,
            'org_name'                => $orgName,
            'ticket_datetime'         => mb_substr($timestampStr, 0, 100),
            'satisfaction_stars'      => mb_substr($stars, 0, 50),
            'is_in_scope'             => $inScope
        ];

        if (count($prepared) >= $limit) break;
    }

    return $prepared;
}

/**
 * Normalize rows submitted directly from the Chrome Extension (04ext_TraffyLP).
 */
function normalize_traffy_extension_rows(array $rows): array {
    $prepared = [];
    $seen = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $ticketId = trim((string)($row['ticket_id'] ?? ''));
        if ($ticketId === '' || strlen($ticketId) > 50 || isset($seen[$ticketId])) continue;
        $seen[$ticketId] = true;

        $stateName = trim((string)($row['state_name'] ?? 'รอรับเรื่อง')) ?: 'รอรับเรื่อง';
        $orgName = trim((string)($row['org_name'] ?? 'อบจ.ลำปาง')) ?: 'อบจ.ลำปาง';

        $ticketDatetime = mb_substr(trim((string)($row['ticket_datetime'] ?? '')), 0, 100);
        $computedScope = ($ticketDatetime !== '' && parse_traffy_ticket_datetime($ticketDatetime) !== null)
            ? is_traffy_ticket_in_scope($ticketDatetime)
            : 0;
        $isInScope = isset($row['is_in_scope'])
            ? (((int)$row['is_in_scope'] === 1) ? $computedScope : 0)
            : $computedScope;

        $prepared[] = [
            'ticket_id'          => mb_substr($ticketId, 0, 50),
            'state_name'         => mb_substr($stateName, 0, 100),
            'problem_type'       => mb_substr(trim((string)($row['problem_type'] ?? 'ทั่วไป')) ?: 'ทั่วไป', 0, 150),
            'description'        => trim((string)($row['description'] ?? '')),
            'photo_url'          => trim((string)($row['photo_url'] ?? '')),
            'location'           => trim((string)($row['location'] ?? '')),
            'org_name'           => $orgName,
            'ticket_datetime'    => $ticketDatetime,
            'satisfaction_stars' => mb_substr(trim((string)($row['satisfaction_stars'] ?? '')), 0, 50),
            'is_in_scope'        => $isInScope
        ];
    }
    return $prepared;
}

/**
 * Scrub Thai Citizen IDs, phone numbers, email addresses, LINE IDs, and HTML tags.
 */
function transform_scrub_pii_text(string $text, int $maxLen = 200): string {
    $clean = strip_tags($text);
    $clean = preg_replace('/\s+/u', ' ', trim($clean));
    if ($clean === '') return '';

    $clean = preg_replace('/(?<!\d)\d{1}[-\s]?\d{4}[-\s]?\d{5}[-\s]?\d{2}[-\s]?\d(?!\d)/u', '[สงวนเลขบัตร]', $clean);
    $clean = preg_replace('/(?<!\d)\d{13}(?!\d)/u', '[สงวนเลขบัตร]', $clean);
    $clean = preg_replace('/(?<!\d)(?:\+66|0)[2689](?:[-.\s]?\d){7,8}(?!\d)/u', '[สงวนเบอร์โทร]', $clean);
    $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[สงวนอีเมล]', $clean);
    $clean = preg_replace('/https?:\/\/line\.me\/\S+/i', '[สงวนลิงก์ไลน์]', $clean);
    $clean = preg_replace('/(?:line\s*(?:id)?|ไอดีไลน์|ไลน์)\s*[:=@]?\s*[a-zA-Z0-9._\-]{3,}/iu', '[สงวนไอดีไลน์]', $clean);

    if (mb_strlen($clean, 'UTF-8') > $maxLen) {
        return mb_substr($clean, 0, $maxLen - 3, 'UTF-8') . '...';
    }
    return $clean;
}

/**
 * Decide whether a complaint ticket needs its upstream timeline fetched/re-analyzed.
 * Skips tickets whose timeline has not moved (same latest event timestamp & follow-up/event count),
 * fetching ONLY new tickets, tickets missing rich timeline, or tickets with new timeline activity.
 *
 * @return array{fetch:bool, reason:string, storedCount:int, storedMaxEpoch:float}
 */
function should_fetch_traffy_timeline(?array $existingDbRow, array $incomingRow): array {
    if ($existingDbRow === null) {
        return ['fetch' => true, 'reason' => 'new_ticket', 'storedCount' => 0, 'storedMaxEpoch' => 0.0];
    }

    $rawTl = (string)($existingDbRow['raw_timeline'] ?? '');
    if ($rawTl === '') {
        return ['fetch' => true, 'reason' => 'missing_timeline', 'storedCount' => 0, 'storedMaxEpoch' => 0.0];
    }

    $storedList = extract_traffy_raw_timeline_list($rawTl);
    if (empty($storedList)) {
        return ['fetch' => true, 'reason' => 'empty_timeline', 'storedCount' => 0, 'storedMaxEpoch' => 0.0];
    }

    $storedCount = count($storedList);
    $storedMaxEpoch = 0.0;
    $storedFollowCount = 0;
    foreach ($storedList as $ev) {
        if (!is_array($ev)) continue;
        $tsStr = trim((string)($ev['updated_on'] ?? ($ev['timestamp'] ?? ($ev['datetime'] ?? ($ev['created_at'] ?? '')))));
        $ep = parse_traffy_float_epoch($tsStr);
        if ($ep !== null && $ep > $storedMaxEpoch) {
            $storedMaxEpoch = $ep;
        }
        $st = trim((string)($ev['tl_state_name'] ?? ($ev['state'] ?? '')));
        if (mb_strpos($st, 'ติดตาม') !== false) {
            $storedFollowCount++;
        }
    }

    // Read previously synced upstream watermark (`_sync_meta`) if recorded inside raw_timeline JSON
    $decodedWrap = json_decode($rawTl, true);
    $syncMeta = (is_array($decodedWrap) && isset($decodedWrap['_sync_meta']) && is_array($decodedWrap['_sync_meta']))
        ? $decodedWrap['_sync_meta']
        : null;

    // 1. Explicit upstream timeline count grew
    if (isset($incomingRow['upstream_timeline_count']) && is_numeric($incomingRow['upstream_timeline_count'])) {
        if ((int)$incomingRow['upstream_timeline_count'] > $storedCount) {
            return ['fetch' => true, 'reason' => 'timeline_count_increased', 'storedCount' => $storedCount, 'storedMaxEpoch' => $storedMaxEpoch];
        }
    }

    // 2. Follow-up count grew beyond stored timeline follow-up events (and beyond last-checked watermark)
    if (isset($incomingRow['count_follow']) && is_numeric($incomingRow['count_follow'])) {
        $baseFollow = max($storedFollowCount, (int)($syncMeta['count_follow'] ?? 0));
        if ((int)$incomingRow['count_follow'] > $baseFollow) {
            return ['fetch' => true, 'reason' => 'new_followup', 'storedCount' => $storedCount, 'storedMaxEpoch' => $storedMaxEpoch];
        }
    }

    // 3. Fast exact watermark check against `_sync_meta` (prevents repeated fetches when Traffy updates last_activity without new timeline items)
    $inLastAct = trim((string)($incomingRow['last_activity'] ?? ''));
    $inInprog  = trim((string)($incomingRow['inprogress_timestamp'] ?? ''));
    $inFinish  = trim((string)($incomingRow['finished_timestamp'] ?? ''));
    if ($syncMeta !== null && $inLastAct !== '') {
        $metaLastAct = trim((string)($syncMeta['last_activity'] ?? ''));
        $metaInprog  = trim((string)($syncMeta['inprogress_timestamp'] ?? ''));
        $metaFinish  = trim((string)($syncMeta['finished_timestamp'] ?? ''));
        if ($metaLastAct !== '' && $inLastAct === $metaLastAct && $inInprog === $metaInprog && $inFinish === $metaFinish) {
            return ['fetch' => false, 'reason' => 'unchanged_skip', 'storedCount' => $storedCount, 'storedMaxEpoch' => $storedMaxEpoch];
        }
    }

    // 4. Compare upstream activity timestamps (last_activity / inprogress_timestamp / finished_timestamp)
    //    using a 2-second drift guard (PostgREST last_activity vs updated_on differs by ~0.04-0.07s)
    $hasUpstreamActivityTs = false;
    foreach (['last_activity', 'inprogress_timestamp', 'finished_timestamp'] as $tsKey) {
        $val = trim((string)($incomingRow[$tsKey] ?? ''));
        if ($val === '') continue;
        $ep = parse_traffy_float_epoch($val);
        if ($ep === null) continue;
        if ($tsKey === 'last_activity') {
            $hasUpstreamActivityTs = true;
        }
        $metaVal = ($syncMeta !== null && !empty($syncMeta[$tsKey])) ? trim((string)$syncMeta[$tsKey]) : '';
        $metaEp  = $metaVal !== '' ? parse_traffy_float_epoch($metaVal) : null;
        $refEp   = max($storedMaxEpoch, $metaEp ?? 0.0);
        if ($refEp > 0.0 && $ep > ($refEp + 2.0)) {
            return ['fetch' => true, 'reason' => 'new_activity:' . $tsKey, 'storedCount' => $storedCount, 'storedMaxEpoch' => $storedMaxEpoch];
        }
    }

    // 4. Fallback for feeds without `last_activity` (e.g. Chrome Extension / public GeoJSON)
    if (!$hasUpstreamActivityTs) {
        $oldState = trim((string)($existingDbRow['state_name'] ?? ''));
        $newState = trim((string)($incomingRow['state_name'] ?? ''));
        $oldOrg   = trim((string)($existingDbRow['org_name'] ?? ''));
        $newOrg   = trim((string)($incomingRow['org_name'] ?? ''));
        if (($newState !== '' && $newState !== $oldState) || ($newOrg !== '' && $newOrg !== $oldOrg)) {
            return ['fetch' => true, 'reason' => 'state_or_org_changed', 'storedCount' => $storedCount, 'storedMaxEpoch' => $storedMaxEpoch];
        }
    }

    // Unchanged: timeline count & timestamps have not moved -> skip re-checking!
    return ['fetch' => false, 'reason' => 'unchanged_skip', 'storedCount' => $storedCount, 'storedMaxEpoch' => $storedMaxEpoch];
}

/**
 * Filter and enrich DB complaint rows strictly for verified "รับเรื่อง โดย อบจ.ลำปาง" cases within optional [windowStartTs, windowEndTs].
 *
 * @return array{matched:array, allPeriodsPaoTotal:int}
 */
function filter_pao_verified_complaints(array $rows, ?int $windowStartTs = null, ?int $windowEndTs = null): array {
    $matched = [];
    $allPeriodsTotal = 0;

    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $tid = (string)($r['ticket_id'] ?? '');
        if ($tid === '' || stripos($tid, 'TEST') !== false) continue;

        if (!empty($r['raw_timeline'])) {
            $tl = analyze_pao_traffy_timeline(
                $r['raw_timeline'],
                (string)($r['ticket_datetime'] ?? ''),
                $windowStartTs,
                $windowEndTs
            );
            if (!$tl['isPaoAccepted']) {
                continue;
            }
            $allPeriodsTotal++;
            if (!$tl['inDateWindow']) {
                continue;
            }
            $copy = $r;
            $copy['state_name']               = $tl['effectiveState'];
            $copy['agency_status']            = $tl['agencyStatus'];
            $copy['org_name']                 = 'อบจ.ลำปาง';
            $copy['accepted_by']              = 'อบจ.ลำปาง';
            $copy['reported_at_iso']          = $tl['reportedAt'] ?? ($r['ticket_datetime'] ?? '');
            $copy['reported_thai_dt']         = $tl['reportedThaiDt'];
            $copy['pao_accepted_ts']          = $tl['paoAcceptedTs'] ?? 0;
            $copy['pao_accepted_at']          = $tl['paoAcceptedAt'];
            $copy['pao_accepted_thai_dt']     = $tl['paoAcceptedThaiDt'];
            $copy['pao_completed_at']         = $tl['paoCompletedAt'];
            $copy['pao_completed_thai_dt']    = $tl['paoCompletedThaiDt'];
            $copy['response_seconds']         = $tl['responseSeconds'];
            $copy['response_duration_text']   = $tl['responseDurationText'];
            $copy['resolution_seconds']       = $tl['resolutionSeconds'];
            $copy['resolution_duration_text'] = $tl['resolutionDurationText'];
            $copy['total_done_seconds']       = $tl['totalDoneSeconds'];
            $copy['total_done_duration_text'] = $tl['totalDoneDurationText'];
            $copy['follow_up_count']          = $tl['followUpCount'];
            $copy['needs_urgent_followup']    = $tl['needsUrgentFollowUp'];
            $copy['latest_event_title']       = $tl['latestEventTitle'] ?? null;
            $copy['latest_event_thai_dt']     = $tl['latestEventThaiDt'] ?? null;
            $copy['latest_event_actor']       = $tl['latestEventActor'] ?? null;
            $copy['latest_event_note']        = $tl['latestEventNote'] ?? null;
            $copy['before_photo_url']         = $tl['beforePhotoUrl'] ?? null;
            $copy['after_photo_url']          = $tl['afterPhotoUrl'] ?? null;
            $copy['amphoe']                   = !empty($r['amphoe'])
                ? (string)$r['amphoe']
                : extract_lampang_amphoe_from_text((string)($r['location'] ?? ''));
            if ($copy['amphoe'] === '' && isset($r['latitude'], $r['longitude']) && is_numeric($r['latitude']) && is_numeric($r['longitude'])) {
                $geoA = resolve_lampang_amphoe_from_coords((float)$r['latitude'], (float)$r['longitude']);
                if ($geoA !== null) $copy['amphoe'] = $geoA['amphoe'];
            }
            $copy['tambon']                   = !empty($r['tambon'])
                ? (string)$r['tambon']
                : extract_lampang_tambon_from_text((string)($r['location'] ?? ''));
            $copy['_tl_analysis']             = $tl;
            $matched[] = $copy;
        } elseif (!empty($r['pao_verified'])) {
            // Pre-verified Zero-PII Cloud Snapshot row
            $allPeriodsTotal++;
            $accTs = !empty($r['pao_accepted_at']) ? strtotime((string)$r['pao_accepted_at']) : false;
            if ($windowStartTs !== null && ($accTs === false || $accTs < $windowStartTs)) continue;
            if ($windowEndTs !== null && ($accTs === false || $accTs > $windowEndTs)) continue;
            $copy = $r;
            $copy['pao_accepted_ts'] = $accTs !== false ? (int)$accTs : 0;
            $matched[] = $copy;
        }
    }

    // Order newest PAO-accepted case first
    usort($matched, function (array $a, array $b): int {
        return ((int)($b['pao_accepted_ts'] ?? 0)) <=> ((int)($a['pao_accepted_ts'] ?? 0));
    });

    return [
        'matched'            => $matched,
        'allPeriodsPaoTotal' => $allPeriodsTotal,
    ];
}

/**
 * Redact PII inside Traffy complaint arrays before storing into public cloud_snapshots or serving fallback JSON.
 * Keeps strictly verified PAO-accepted cases with pre-computed Zero-PII timeline metrics (never raw_timeline).
 */
function sanitize_traffy_rows_zero_pii(array $rows): array {
    $filtered = filter_pao_verified_complaints($rows, null, null);
    $out = [];
    foreach ($filtered['matched'] as $r) {
        $copy = $r;
        $copy['pao_verified'] = true;
        $copy['description']  = transform_scrub_pii_text((string)($r['description'] ?? ''), 240);
        $copy['location']     = transform_scrub_pii_text((string)($r['location'] ?? ''), 150);
        unset($copy['raw_timeline'], $copy['_tl_analysis'], $copy['reporter_phone'], $copy['reporter_email'], $copy['reporter_name']);
        $out[] = $copy;
    }
    return $out;
}
