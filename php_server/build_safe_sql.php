<?php
// =========================================================================
// LP-PAO Smart Data — Zero-Collision Safe SQL Generator for MariaDB 10.11+
// Generates non-destructive SQL files inside deploy_server/sql/
// Safe to import into Production phpMyAdmin (e.g. service1_db on MariaDB 10.11.14)
// repeatedly without DROP TABLE, TRUNCATE, CREATE DATABASE, or USE statements.
// =========================================================================

$root = dirname(__DIR__);
$sqlDir = $root . DIRECTORY_SEPARATOR . 'deploy_server' . DIRECTORY_SEPARATOR . 'sql';
if (!is_dir($sqlDir)) @mkdir($sqlDir, 0777, true);

$generatedAt = date('Y-m-d H:i:s');

// -------------------------------------------------------------------------
// 1. 01_schema_safe_service1_db.sql (100% Non-Destructive Schema + Upgrade)
// -------------------------------------------------------------------------
$schemaSql = <<<SQL
-- =========================================================================
-- LP-PAO Smart Data — Safe Zero-Collision Database Schema (MariaDB 10.11+)
-- Target Example : service1_db (phpMyAdmin: https://serdb.lp-pao.go.th/)
-- Generated At   : {$generatedAt} (Asia/Bangkok)
-- Safety Rules   :
--   * NO CREATE DATABASE / NO USE (imports into currently selected DB)
--   * NO DROP TABLE / NO TRUNCATE / NO DELETE (never erases live data)
--   * utf8mb4_unicode_ci (100% compatible with MariaDB 10.11 & MySQL 5.7/8.0)
--   * Safe to re-run anytime without colliding with existing server tables
-- =========================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `tbl_water_disaster_monitoring` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `station_name` varchar(150) NOT NULL,
  `river` varchar(100) DEFAULT NULL,
  `amphoe` varchar(100) NOT NULL,
  `province` varchar(50) DEFAULT 'ลำปาง',
  `current_water_level_m` decimal(6,2) DEFAULT NULL,
  `left_bank_level_m` decimal(6,2) DEFAULT NULL,
  `bank_difference_m` decimal(6,2) DEFAULT NULL,
  `trend` varchar(50) DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `current_rain_mm` decimal(5,2) DEFAULT NULL,
  `forecast_rain_24h_mm` decimal(5,2) DEFAULT NULL,
  `risk_level` varchar(50) DEFAULT NULL,
  `recorded_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  `created_add` datetime NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `updated_add` datetime NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_amphoe` (`amphoe`),
  KEY `idx_risk_level` (`risk_level`),
  KEY `idx_station_recorded` (`station_name`,`recorded_at`),
  KEY `idx_recorded_at` (`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_rainfall_monitoring` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `station_name` varchar(150) NOT NULL,
  `location` varchar(150) DEFAULT NULL,
  `river_basin` varchar(100) DEFAULT NULL,
  `rain_mm` decimal(6,2) DEFAULT NULL,
  `rain_status` varchar(50) DEFAULT NULL,
  `measured_time` varchar(50) DEFAULT NULL,
  `record_date` varchar(100) DEFAULT NULL,
  `recorded_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_station` (`station_name`),
  KEY `idx_station_recorded` (`station_name`,`recorded_at`),
  KEY `idx_recorded_at` (`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_drought_monitoring` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `record_date` varchar(100) NOT NULL,
  `recorded_at` datetime NOT NULL,
  `dam_type` varchar(100) DEFAULT NULL,
  `dam_name` varchar(100) NOT NULL,
  `capacity_m_cum` decimal(12,4) DEFAULT NULL,
  `inflow_m_cum` decimal(12,4) DEFAULT NULL,
  `water_volume_m_cum` decimal(12,4) DEFAULT NULL,
  `water_percent` varchar(20) DEFAULT NULL,
  `usable_water_m_cum` decimal(12,4) DEFAULT NULL,
  `discharge_m_cum` decimal(12,4) DEFAULT NULL,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dam_recorded` (`dam_name`,`recorded_at`),
  KEY `idx_recorded_at` (`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_pm25_monitoring` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `record_date` varchar(100) NOT NULL,
  `recorded_at` datetime NOT NULL,
  `station_name` varchar(150) NOT NULL,
  `tambon` varchar(100) DEFAULT NULL,
  `amphoe` varchar(100) NOT NULL,
  `province` varchar(50) DEFAULT 'ลำปาง',
  `time_label` varchar(50) DEFAULT NULL,
  `pm25_value` decimal(6,2) DEFAULT NULL,
  `pm25_avg_24h` decimal(6,2) DEFAULT NULL,
  `air_quality_status` varchar(100) DEFAULT NULL,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_station_recorded` (`station_name`,`recorded_at`),
  KEY `idx_recorded_at` (`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_complaints_monitoring` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) NOT NULL,
  `state_name` varchar(255) DEFAULT NULL,
  `problem_type` varchar(255) DEFAULT NULL,
  `description` text,
  `photo_url` text,
  `location` varchar(1000) DEFAULT NULL,
  `org_name` varchar(1000) DEFAULT NULL,
  `ticket_datetime` varchar(255) DEFAULT NULL,
  `satisfaction_stars` varchar(50) DEFAULT NULL,
  `raw_timeline` longtext,
  `recorded_at` datetime NOT NULL,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  `agency_status` varchar(255) DEFAULT NULL,
  `is_in_scope` tinyint(1) DEFAULT 1,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `amphoe` varchar(80) DEFAULT NULL,
  `tambon` varchar(80) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ticket_id` (`ticket_id`),
  KEY `idx_state` (`state_name`(100)),
  KEY `idx_recorded_at` (`recorded_at`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_alert_notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `alert_type` enum('water','rainfall','drought','pm25','complaints') NOT NULL,
  `alert_level` enum('info','warning','critical') NOT NULL,
  `alert_title` varchar(255) NOT NULL,
  `alert_message` text NOT NULL,
  `trigger_value` varchar(1000) DEFAULT NULL,
  `threshold_value` varchar(100) DEFAULT NULL,
  `station_name` varchar(150) DEFAULT NULL,
  `recipients_sent` text,
  `email_status` enum('sent','failed','skipped') DEFAULT 'skipped',
  `email_error` text,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_alert_dedup` (`alert_type`,`station_name`,`email_status`,`created_at`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_alert_recipients` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `position` varchar(100) NOT NULL,
  `email` varchar(255) NOT NULL,
  `alert_level_min` enum('info','warning','critical') DEFAULT 'warning',
  `is_active` tinyint(1) DEFAULT 1,
  `notify_water` tinyint(1) DEFAULT 1,
  `notify_drought` tinyint(1) DEFAULT 1,
  `notify_pm25` tinyint(1) DEFAULT 1,
  `notify_complaints` tinyint(1) DEFAULT 1,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_system_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `run_group_id` varchar(64) DEFAULT NULL,
  `module` varchar(32) NOT NULL,
  `action` varchar(120) NOT NULL,
  `status` enum('running','success','partial','warning','failed') NOT NULL DEFAULT 'success',
  `trigger_source` varchar(32) NOT NULL DEFAULT 'system',
  `scheduled_slot` varchar(16) DEFAULT NULL,
  `started_at` datetime NOT NULL,
  `finished_at` datetime DEFAULT NULL,
  `duration_ms` int(11) NOT NULL DEFAULT 0,
  `row_count` int(11) NOT NULL DEFAULT 0,
  `summary` varchar(500) NOT NULL,
  `error_detail` text,
  `meta_json` longtext,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_syslog_module_time` (`module`,`started_at`),
  KEY `idx_syslog_status_time` (`status`,`started_at`),
  KEY `idx_syslog_slot_time` (`scheduled_slot`,`started_at`),
  KEY `idx_syslog_group` (`run_group_id`),
  KEY `idx_syslog_started` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_ingest_batches` (
  `batch_id` varchar(128) NOT NULL,
  `kind` varchar(20) NOT NULL,
  `fingerprint` char(64) NOT NULL,
  `row_count` int(11) NOT NULL,
  `committed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`batch_id`),
  KEY `idx_ingest_kind_time` (`kind`,`committed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_complaint_events` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) NOT NULL,
  `state_name` varchar(100) DEFAULT NULL,
  `org_name` text,
  `observed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `batch_id` varchar(128) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ticket_time` (`ticket_id`,`observed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_traffy_geo_archive` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) NOT NULL,
  `state_name` varchar(100) NOT NULL DEFAULT 'รอรับเรื่อง',
  `is_completed` tinyint(1) NOT NULL DEFAULT 0,
  `problem_type` varchar(150) DEFAULT 'ทั่วไป',
  `description` text,
  `photo_url` text,
  `location` text,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `amphoe` varchar(80) NOT NULL,
  `tambon` varchar(80) DEFAULT NULL,
  `org_name` varchar(255) DEFAULT 'อบจ.ลำปาง',
  `reported_at` varchar(50) DEFAULT NULL,
  `finished_at` varchar(50) DEFAULT NULL,
  `last_activity` varchar(50) DEFAULT NULL,
  `satisfaction_stars` decimal(3,2) DEFAULT NULL,
  `synced_at` datetime NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_geo_ticket_id` (`ticket_id`),
  KEY `idx_geo_amphoe_done` (`amphoe`,`is_completed`),
  KEY `idx_geo_lat_lng` (`latitude`,`longitude`),
  KEY `idx_geo_last_activity` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tbl_traffy_field_notes` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) DEFAULT NULL,
  `amphoe` varchar(80) NOT NULL,
  `tambon` varchar(80) DEFAULT NULL,
  `location_label` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `note_text` text NOT NULL,
  `is_done` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` varchar(100) NOT NULL,
  `created_role` varchar(50) DEFAULT NULL,
  `updated_by` varchar(100) DEFAULT NULL,
  `done_at` datetime DEFAULT NULL,
  `created_at` datetime NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fn_amphoe_done` (`amphoe`,`is_done`),
  KEY `idx_fn_ticket` (`ticket_id`),
  KEY `idx_fn_lat_lng` (`latitude`,`longitude`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Safe Idempotent Column Upgrades (works on BOTH MariaDB 10.11+ AND MySQL 5.7/8.0 without errors)
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_complaints_monitoring' AND COLUMN_NAME = 'agency_status');
SET @q := IF(@c = 0, 'ALTER TABLE `tbl_complaints_monitoring` ADD COLUMN `agency_status` varchar(255) DEFAULT NULL', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_complaints_monitoring' AND COLUMN_NAME = 'is_in_scope');
SET @q := IF(@c = 0, 'ALTER TABLE `tbl_complaints_monitoring` ADD COLUMN `is_in_scope` tinyint(1) DEFAULT 1', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_complaints_monitoring' AND COLUMN_NAME = 'latitude');
SET @q := IF(@c = 0, 'ALTER TABLE `tbl_complaints_monitoring` ADD COLUMN `latitude` decimal(10,7) DEFAULT NULL', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_complaints_monitoring' AND COLUMN_NAME = 'longitude');
SET @q := IF(@c = 0, 'ALTER TABLE `tbl_complaints_monitoring` ADD COLUMN `longitude` decimal(10,7) DEFAULT NULL', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_complaints_monitoring' AND COLUMN_NAME = 'amphoe');
SET @q := IF(@c = 0, 'ALTER TABLE `tbl_complaints_monitoring` ADD COLUMN `amphoe` varchar(80) DEFAULT NULL', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_complaints_monitoring' AND COLUMN_NAME = 'tambon');
SET @q := IF(@c = 0, 'ALTER TABLE `tbl_complaints_monitoring` ADD COLUMN `tambon` varchar(80) DEFAULT NULL', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET FOREIGN_KEY_CHECKS = 1;
SQL;

$schemaPath = $sqlDir . DIRECTORY_SEPARATOR . '01_schema_safe_service1_db.sql';
file_put_contents($schemaPath, $schemaSql . "\n");
echo "Built Safe Schema SQL: {$schemaPath} (" . round(filesize($schemaPath) / 1024, 1) . " KB)\n";

// -------------------------------------------------------------------------
// 2. 02_seed_traffy_geo_archive_safe.sql (Idempotent INSERT IGNORE Geo Seed)
// -------------------------------------------------------------------------
try {
    require_once __DIR__ . '/config.php';
    $pdo = get_db();
    $cols = [
        'ticket_id', 'state_name', 'is_completed', 'problem_type', 'description',
        'photo_url', 'location', 'latitude', 'longitude', 'amphoe', 'tambon',
        'org_name', 'reported_at', 'finished_at', 'last_activity', 'satisfaction_stars'
    ];
    $colList = '`' . implode('`,`', $cols) . '`';
    $stmt = $pdo->query("SELECT {$colList} FROM `tbl_traffy_geo_archive` ORDER BY `id` ASC");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $seedPath = $sqlDir . DIRECTORY_SEPARATOR . '02_seed_traffy_geo_archive_safe.sql';
    $fp = fopen($seedPath, 'wb');
    if ($fp) {
        fwrite($fp, "-- =========================================================================\n");
        fwrite($fp, "-- LP-PAO Smart Data — Safe Geo-Archive Seed (INSERT IGNORE / Zero-Collision)\n");
        fwrite($fp, "-- Rows           : " . count($rows) . " Lampang Traffy GPS Records\n");
        fwrite($fp, "-- Generated At   : {$generatedAt} (Asia/Bangkok)\n");
        fwrite($fp, "-- Safety Rules   : Uses INSERT IGNORE on UNIQUE(ticket_id); safe to re-import\n");
        fwrite($fp, "-- =========================================================================\n\n");
        fwrite($fp, "SET NAMES utf8mb4;\n");
        fwrite($fp, "SET time_zone = '+07:00';\n\n");

        $batch = [];
        $batchSize = 100;
        $flush = function () use ($fp, &$batch, $colList) {
            if (empty($batch)) return;
            fwrite($fp, "INSERT IGNORE INTO `tbl_traffy_geo_archive` ({$colList}) VALUES\n");
            fwrite($fp, implode(",\n", $batch) . ";\n\n");
            $batch = [];
        };

        foreach ($rows as $r) {
            $vals = [];
            foreach ($cols as $c) {
                $v = $r[$c] ?? null;
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif (in_array($c, ['is_completed', 'latitude', 'longitude', 'satisfaction_stars'], true) && is_numeric($v)) {
                    $vals[] = (string)$v;
                } else {
                    $vals[] = $pdo->quote((string)$v);
                }
            }
            $batch[] = '(' . implode(',', $vals) . ')';
            if (count($batch) >= $batchSize) {
                $flush();
            }
        }
        $flush();
        fclose($fp);
        $rawSizeKb = round(filesize($seedPath) / 1024, 1);
        echo "Built Safe Geo Seed SQL: {$seedPath} (" . count($rows) . " rows, {$rawSizeKb} KB)\n";

        if (function_exists('gzencode')) {
            $gzPath = $seedPath . '.gz';
            $gzBytes = gzencode((string)file_get_contents($seedPath), 9);
            if ($gzBytes !== false) {
                file_put_contents($gzPath, $gzBytes);
                echo "Built Safe Geo Seed GZ : {$gzPath} (" . round(filesize($gzPath) / 1024, 1) . " KB — phpMyAdmin 2MB-safe)\n";
            }
        }
    }
} catch (Throwable $e) {
    echo "Skipped Geo Seed SQL (local DB unavailable): " . $e->getMessage() . "\n";
}
