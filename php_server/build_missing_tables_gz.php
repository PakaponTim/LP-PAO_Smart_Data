<?php
// =========================================================================
// LP-PAO Smart Data — Per-Table Safe Gzip SQL Exporter (MariaDB 10.11+)
// Exports the 7 missing tables into phpMyAdmin-friendly <= 1.5 MB .sql.gz
// chunks with INSERT IGNORE / zero DROP TABLE / zero CREATE DATABASE.
// =========================================================================

ini_set('memory_limit', '512M');
set_time_limit(0);

require_once __DIR__ . '/config.php';
$pdo = get_db();

$outDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'deploy_server' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'tables_gz';
if (!is_dir($outDir)) @mkdir($outDir, 0777, true);
// Clean old chunks in tables_gz
foreach (glob($outDir . DIRECTORY_SEPARATOR . '*.sql*') ?: [] as $old) {
    @unlink($old);
}

$tables = [
    'tbl_traffy_field_notes',
    'tbl_traffy_geo_archive',
    'tbl_system_logs',
    'tbl_water_disaster_monitoring',
    'tbl_drought_monitoring',
    'tbl_pm25_monitoring',
    'tbl_rainfall_monitoring',
];

$maxRawBytesPerPart = 6 * 1024 * 1024; // ~6 MB raw SQL compresses to ~0.7–1.2 MB .sql.gz (safely under 2MB phpMyAdmin limit!)
$batchSize = 250;

foreach ($tables as $idx => $table) {
    $num = str_pad((string)($idx + 1), 2, '0', STR_PAD_LEFT);
    $cols = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
    $colList = '`' . implode('`,`', $cols) . '`';
    $totalRows = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();

    if ($totalRows === 0) {
        echo "[{$num}] {$table}: 0 rows (schema already in 01_schema_safe_service1_db.sql)\n";
        continue;
    }

    $part = 1;
    $writtenRows = 0;
    $partRows = 0;
    $buf = '';
    $batch = [];

    $header = "-- LP-PAO Smart Data | Table: {$table} | Safe INSERT IGNORE (MariaDB 10.11+)\n"
            . "SET NAMES utf8mb4;\nSET time_zone = '+07:00';\nSET FOREIGN_KEY_CHECKS = 0;\n\n";

    $savePart = function () use (&$buf, &$part, &$partRows, $outDir, $num, $table, $header) {
        if ($buf === '') return;
        $pStr = str_pad((string)$part, 2, '0', STR_PAD_LEFT);
        $content = $header . $buf . "SET FOREIGN_KEY_CHECKS = 1;\n";
        $gzPath = $outDir . DIRECTORY_SEPARATOR . "{$num}_{$table}_part{$pStr}.sql.gz";
        file_put_contents($gzPath, gzencode($content, 9));
        $kb = round(filesize($gzPath) / 1024, 1);
        echo "  -> " . basename($gzPath) . " ({$partRows} rows, {$kb} KB)\n";
        $part++;
        $partRows = 0;
        $buf = '';
    };

    $flushBatch = function () use (&$batch, &$buf, $table, $colList) {
        if (empty($batch)) return;
        $buf .= "INSERT IGNORE INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n";
        $batch = [];
    };

    echo "[{$num}] Exporting {$table} ({$totalRows} rows)...\n";

    // Stream with PK pagination to stay low-RAM & reliable
    $lastId = 0;
    while (true) {
        $stmt = $pdo->prepare("SELECT {$colList} FROM `{$table}` WHERE `id` > ? ORDER BY `id` ASC LIMIT 5000");
        $stmt->execute([$lastId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) break;

        foreach ($rows as $r) {
            $lastId = (int)$r['id'];
            $vals = [];
            foreach ($cols as $c) {
                $v = $r[$c];
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif ($c === 'id' || is_int($v)) {
                    $vals[] = (string)$v;
                } else {
                    $vals[] = $pdo->quote((string)$v);
                }
            }
            $batch[] = '(' . implode(',', $vals) . ')';
            $writtenRows++;
            $partRows++;

            if (count($batch) >= $batchSize) {
                $flushBatch();
                if (strlen($buf) >= $maxRawBytesPerPart) {
                    $savePart();
                }
            }
        }
    }
    $flushBatch();
    $savePart();
}
echo "DONE! All missing-table .sql.gz chunks ready in {$outDir}\n";
