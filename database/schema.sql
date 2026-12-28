-- ============================================================================
-- ThermoGuard IoT - Skema Database MySQL (Standalone)
-- Kompatibel dengan MySQL 5.7+ / MySQL 8.0+ / MariaDB 10.3+ (Laragon)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `pemantauan_suhu`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `pemantauan_suhu`;

-- 1. Tabel Pengaturan Sistem
CREATE TABLE IF NOT EXISTS `settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Tabel Ruangan & Status Terkini Perangkat ESP32
CREATE TABLE IF NOT EXISTS `rooms` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(50) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) DEFAULT '',
  `device_variant` ENUM('esp32_touch','esp32_standalone','other') NOT NULL DEFAULT 'esp32_touch',
  `sensor_type` ENUM('DHT22','SHT31','OTHER') NOT NULL DEFAULT 'DHT22',
  `temp_min` DECIMAL(5,2) NOT NULL DEFAULT 18.00,
  `temp_max` DECIMAL(5,2) NOT NULL DEFAULT 25.00,
  `humi_min` DECIMAL(5,2) NOT NULL DEFAULT 40.00,
  `humi_max` DECIMAL(5,2) NOT NULL DEFAULT 65.00,
  `last_temp` DECIMAL(5,2) DEFAULT NULL,
  `last_humi` DECIMAL(5,2) DEFAULT NULL,
  `last_temp_raw` DECIMAL(5,2) DEFAULT NULL,
  `last_humi_raw` DECIMAL(5,2) DEFAULT NULL,
  `offset_temp` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `offset_humi` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `last_rssi` INT DEFAULT NULL,
  `last_ip` VARCHAR(45) DEFAULT NULL,
  `firmware_version` VARCHAR(32) DEFAULT NULL,
  `last_seen_at` DATETIME DEFAULT NULL,
  `is_simulated` TINYINT(1) NOT NULL DEFAULT 0,
  `sensor_ok` TINYINT(1) NOT NULL DEFAULT 1,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rooms_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Tabel Riwayat Pembacaan Berkala (untuk Grafik & Tren)
CREATE TABLE IF NOT EXISTS `readings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id` INT UNSIGNED NOT NULL,
  `temperature` DECIMAL(5,2) NOT NULL,
  `humidity` DECIMAL(5,2) NOT NULL,
  `temp_raw` DECIMAL(5,2) DEFAULT NULL,
  `humi_raw` DECIMAL(5,2) DEFAULT NULL,
  `temp_min` DECIMAL(5,2) DEFAULT NULL,
  `temp_max` DECIMAL(5,2) DEFAULT NULL,
  `humi_min` DECIMAL(5,2) DEFAULT NULL,
  `humi_max` DECIMAL(5,2) DEFAULT NULL,
  `is_simulated` TINYINT(1) NOT NULL DEFAULT 0,
  `rssi` INT DEFAULT NULL,
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_readings_room_time` (`room_id`, `recorded_at`),
  CONSTRAINT `fk_readings_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Tabel Log Jadwal Tetap Harian (mis. 08:00 & 14:00 untuk Laporan Resmi)
CREATE TABLE IF NOT EXISTS `scheduled_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id` INT UNSIGNED NOT NULL,
  `log_date` DATE NOT NULL,
  `schedule_slot` VARCHAR(10) NOT NULL,
  `temperature` DECIMAL(5,2) NOT NULL,
  `humidity` DECIMAL(5,2) NOT NULL,
  `status` ENUM('NORMAL','WARNING') NOT NULL DEFAULT 'NORMAL',
  `temp_min` DECIMAL(5,2) DEFAULT NULL,
  `temp_max` DECIMAL(5,2) DEFAULT NULL,
  `humi_min` DECIMAL(5,2) DEFAULT NULL,
  `humi_max` DECIMAL(5,2) DEFAULT NULL,
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_schedule_room_date_slot` (`room_id`, `log_date`, `schedule_slot`),
  KEY `idx_schedule_date` (`log_date`),
  CONSTRAINT `fk_schedule_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Tabel Peringatan (Alert) Pelanggaran Ambang Batas
CREATE TABLE IF NOT EXISTS `alerts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id` INT UNSIGNED NOT NULL,
  `metric` ENUM('TEMPERATURE','HUMIDITY','CONNECTION','SENSOR') NOT NULL,
  `alert_type` ENUM('HIGH','LOW','OFFLINE','ERROR') NOT NULL,
  `measured_value` DECIMAL(5,2) DEFAULT NULL,
  `threshold_value` DECIMAL(5,2) DEFAULT NULL,
  `message` VARCHAR(255) NOT NULL,
  `is_acknowledged` TINYINT(1) NOT NULL DEFAULT 0,
  `acknowledged_at` DATETIME DEFAULT NULL,
  `resolved_at` DATETIME DEFAULT NULL,
  `open_key` VARCHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alerts_open_key` (`open_key`),
  KEY `idx_alerts_active` (`room_id`, `is_acknowledged`, `created_at`),
  CONSTRAINT `fk_alerts_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Tabel Akun Login Dashboard
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Data Awal (Seed Default)
-- ============================================================================
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
  ('site_name', 'ThermoGuard IoT'),
  ('institution_name', 'Sistem Pemantauan Suhu & Kelembaban Ruangan'),
  ('device_api_key', 'thermo-key-2026'),
  ('offline_timeout_sec', '120'),
  ('log_interval_min', '5'),
  ('schedule_times', '08:00,14:00'),
  ('schedule_window_min', '15');

INSERT IGNORE INTO `rooms` (`code`, `name`, `description`, `device_variant`, `sensor_type`, `temp_min`, `temp_max`, `humi_min`, `humi_max`) VALUES
  ('ruang_utama', 'Ruang Utama', 'Area pemantauan utama dengan layar sentuh ESP32', 'esp32_touch', 'DHT22', 18.00, 25.00, 40.00, 65.00),
  ('ruang_penyimpanan', 'Ruang Penyimpanan', 'Area penyimpanan alat/bahan sensitif suhu', 'esp32_standalone', 'SHT31', 18.00, 24.00, 35.00, 60.00),
  ('ruang_server', 'Ruang Server & Panel', 'Area perangkat jaringan dan server lokal', 'esp32_standalone', 'DHT22', 18.00, 27.00, 30.00, 65.00);
