#pragma once

// ============================================================================
// KONFIGURASI HARDWARE - VARIAN A: ESP32 LAYAR SENTUH (CYD ESP32-2432S028R)
// ============================================================================

#define FIRMWARE_VERSION "2.3.0-touch"

// --- PILIH SALAH SATU SENSOR (beri komentar // pada yang tidak dipakai) ---
#define SENSOR_TYPE_DHT22
// #define SENSOR_TYPE_SHT31

// --- PIN SENSOR PADA KONEKTOR CN1 (JST 4-PIN 1.25mm BEBAS KONFLIK DI CYD) ---
// Konektor CN1 CYD: [GND] [IO22] [IO27] [3.3V]
#define DHT_PIN       27      // Data DHT22 dihubungkan ke CN1 -> GPIO 27
#define I2C_SDA_PIN   27      // SDA SHT31 dihubungkan ke CN1 -> GPIO 27
#define I2C_SCL_PIN   22      // SCL SHT31 dihubungkan ke CN1 -> GPIO 22
#define SHT31_ADDR    0x44    // Alamat I2C default modul SHT31 (0x44 atau 0x45)

// --- PIN TOUCHSCREEN XPT2046 (BAWAAN BOARD CYD ESP32-2432S028R) ---
#define TOUCH_CS      33
#define TOUCH_CLK     25
#define TOUCH_MOSI    32
#define TOUCH_MISO    39
#define TOUCH_IRQ     36

// Kalibrasi koordinat sentuh (sesuaikan bila orientasi layar berbeda)
#define TOUCH_X_MIN   232
#define TOUCH_X_MAX   3716
#define TOUCH_Y_MIN   18
#define TOUCH_Y_MAX   3789

// --- PIN BACKLIGHT TFT ---
#define TFT_BACKLIGHT 21

// --- NILAI DEFAULT AWAL (BISA DIUBAH KAPAN SAJA VIA CAPTIVE PORTAL WIFI) ---
#define DEFAULT_SERVER_URL "http://192.168.1.10/pemantauan-suhu/api/ingest.php"
#define DEFAULT_API_KEY    "thermo-key-2026"
#define DEFAULT_ROOM_CODE  "ruang_utama"
#define DEFAULT_ROOM_NAME  "RUANG UTAMA"

// --- PENGATURAN CAPTIVE PORTAL & INTERVAL ---
#define AP_PORTAL_SSID     "ThermoGuard-Touch-Setup"
#define AP_PORTAL_PASS     "12345678"
#define PORTAL_TIMEOUT_SEC 180

#define SENSOR_INTERVAL_MS 2000UL    // Baca sensor tiap 2 detik
#define UPLOAD_INTERVAL_MS 10000UL   // Kirim ke server tiap 10 detik
#define UI_REFRESH_MS      800UL     // Refresh angka layar tiap 0,8 detik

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
