#pragma once

// ============================================================================
// KONFIGURASI HARDWARE - VARIAN B: ESP32 STANDALONE (DEVKIT V1 TANPA LAYAR)
// ============================================================================

#define FIRMWARE_VERSION "2.3.0-standalone"

// --- PILIH SALAH SATU SENSOR (beri komentar // pada yang tidak dipakai) ---
#define SENSOR_TYPE_DHT22
// #define SENSOR_TYPE_SHT31

// --- PIN SENSOR PADA ESP32 DEVKIT V1 (30-PIN / 38-PIN) ---
#define DHT_PIN        4      // Data DHT22 dihubungkan ke GPIO 4
#define I2C_SDA_PIN    21     // SDA SHT31 (I2C Default ESP32) -> GPIO 21
#define I2C_SCL_PIN    22     // SCL SHT31 (I2C Default ESP32) -> GPIO 22
#define SHT31_ADDR     0x44   // Alamat I2C default modul SHT31 (0x44 atau 0x45)

// --- INDIKATOR LED & TOMBOL SETUP ---
#define LED_STATUS_PIN 2      // LED Biru bawaan ESP32 DevKit V1
#define PORTAL_BTN_PIN 0      // Tombol BOOT bawaan ESP32 (tahan 3 detik -> buka Portal WiFi)
#define BTN_HOLD_MS    3000UL

// --- NILAI DEFAULT AWAL (BISA DIUBAH KAPAN SAJA VIA CAPTIVE PORTAL WIFI) ---
#define DEFAULT_SERVER_URL "http://192.168.1.10/pemantauan-suhu/api/ingest.php"
#define DEFAULT_API_KEY    "thermo-key-2026"
#define DEFAULT_ROOM_CODE  "ruang_penyimpanan"
#define DEFAULT_ROOM_NAME  "Ruang Penyimpanan"

// --- PENGATURAN CAPTIVE PORTAL & INTERVAL ---
#define AP_PORTAL_SSID     "ThermoGuard-Node-Setup"
#define AP_PORTAL_PASS     "12345678"
#define PORTAL_TIMEOUT_SEC 180

#define SENSOR_INTERVAL_MS 2000UL
#define UPLOAD_INTERVAL_MS 10000UL

#define SENSOR_FAIL_LIMIT  3         // Gagal baca berturut-turut sebelum dianggap SENSOR ERROR

// --- PENYANGGA DATA SAAT SERVER/WIFI MATI ---
#define BACKLOG_INTERVAL_MS 300000UL  // Simpan 1 data tiap 5 menit
#define BACKLOG_MAX         576       // 48 jam
#define BACKLOG_BATCH       20        // Data susulan per kiriman

// --- NTP SERVER (WIB / GMT+7) ---
#define NTP_SERVER_1       "pool.ntp.org"
#define NTP_SERVER_2       "time.google.com"
#define GMT_OFFSET_SEC     (7 * 3600)
#define DAYLIGHT_OFFSET    0
