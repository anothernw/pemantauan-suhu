# ThermoGuard IoT

Sistem pemantauan suhu dan kelembaban banyak ruangan secara realtime. Perangkat **ESP32** membaca sensor **DHT22** atau **SHT31**, lalu mengirim data lewat WiFi ke dashboard **PHP + MySQL** yang berjalan di jaringan lokal, tanpa cloud dan tanpa internet.

![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4) ![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-5.7%2B%20%2F%2010.3%2B-4479A1) ![ESP32](https://img.shields.io/badge/ESP32-Arduino-E7352C)

![Dashboard realtime](docs/images/dashboard.png)

*Semua angka pada tangkapan layar adalah data contoh.*

## Daftar Isi

- [Fitur](#fitur)
- [Cara Kerja](#cara-kerja)
- [Perangkat Keras](#perangkat-keras)
- [Wiring Diagram](#wiring-diagram)
- [Instalasi Server](#instalasi-server)
- [Instalasi Firmware](#instalasi-firmware)
- [Penggunaan](#penggunaan)
- [API Perangkat](#api-perangkat)
- [Keamanan](#keamanan)
- [Batasan](#batasan)
- [Struktur Proyek](#struktur-proyek)
- [Lisensi](#lisensi)

## Fitur

**Dashboard web**
- Suhu, kelembaban, status online, dan sinyal WiFi semua ruangan, diperbarui tiap 5 detik.
- Grafik per ruangan dan riwayat, baik log berkala maupun jadwal tetap (misalnya 08:00 dan 14:00).
- Alert otomatis untuk nilai di luar batas, perangkat offline, dan sensor rusak. Alert tertutup sendiri saat kondisi normal.
- Batas suhu dan kelembaban berbeda untuk tiap ruangan, dan ikut tersimpan di setiap catatan.
- Laporan siap cetak atau PDF dengan kolom tanda tangan, dan ekspor CSV untuk Excel.
- Login, dan mode simulasi yang terpisah dari laporan.

**Firmware ESP32**
- Dua varian: layar sentuh 2,8" (CYD) dan standalone tanpa layar.
- WiFi, alamat server, dan kode ruangan diatur dari HP tanpa flash ulang.
- Offset kalibrasi tersimpan di perangkat.
- Saat server atau WiFi mati, data disimpan sampai 48 jam lalu dikirim susulan.

| Grafik per ruangan | Laporan cetak |
| :---: | :---: |
| ![Grafik](docs/images/grafik.png) | ![Laporan](docs/images/laporan.png) |

## Cara Kerja

```mermaid
flowchart LR
    S1[DHT22 / SHT31] --> E1[ESP32 Layar Sentuh]
    S2[DHT22 / SHT31] --> E2[ESP32 Standalone]
    E1 -- "HTTP POST JSON, tiap 10 detik" --> A[api/ingest.php]
    E2 -- "HTTP POST JSON, tiap 10 detik" --> A
    A --> D[(MySQL)]
    D --> W[Dashboard, alert, laporan]
    A -. "batas suhu & nama ruangan" .-> E1
```

Data yang masuk selalu memperbarui tampilan realtime. Riwayat dicatat tiap 5 menit (bisa diubah), ditambah saat nilai keluar atau masuk batas, atau saat lonjakan memburuk.

## Perangkat Keras

| | Varian A: Layar Sentuh | Varian B: Standalone |
| :--- | :--- | :--- |
| Board | ESP32-2432S028R (CYD 2,8") | ESP32 DevKit V1 (30/38-pin) |
| Tampilan | Layar sentuh 240×320 | LED bawaan (GPIO 2) |
| Kalibrasi | Di layar: SET → KALIBRASI | Lewat portal WiFi |
| Daya | USB 5V 2A | USB 5V 1A |
| Firmware | [`firmware/esp32_touchscreen`](firmware/esp32_touchscreen) | [`firmware/esp32_standalone`](firmware/esp32_standalone) |

Daftar komponen lengkap dan perbandingan sensor: [docs/PERANGKAT_DAN_BOM.md](docs/PERANGKAT_DAN_BOM.md).

## Wiring Diagram

> [!WARNING]
> Beri daya sensor dari **3.3V**, bukan 5V. Cabut USB sebelum memasang atau mengubah kabel.

### 1A. ESP32 Layar Sentuh + DHT22

![Wiring CYD dan DHT22](docs/images/wiring-cyd-dht22.svg)

| CYD (port CN1) | DHT22 modul 3-pin | Kabel |
| :--- | :--- | :--- |
| 3.3V | VCC / + | Merah |
| IO27 | DATA / OUT | Kuning |
| GND | GND / - | Hitam |
| IO22 | tidak dipakai | - |

### 1B. ESP32 Layar Sentuh + SHT31

![Wiring CYD dan SHT31](docs/images/wiring-cyd-sht31.svg)

| CYD (port CN1) | SHT31 | Kabel |
| :--- | :--- | :--- |
| 3.3V | VIN / VCC | Merah |
| IO27 | SDA | Kuning |
| IO22 | SCL | Biru |
| GND | GND | Hitam |

### 2A. ESP32 Standalone + DHT22

![Wiring DevKit dan DHT22](docs/images/wiring-dev-dht22.svg)

| DevKit V1 | DHT22 modul 3-pin | Kabel |
| :--- | :--- | :--- |
| 3V3 | VCC / + | Merah |
| GPIO 4 | DATA / OUT | Kuning |
| GND | GND / - | Hitam |

### 2B. ESP32 Standalone + SHT31

![Wiring DevKit dan SHT31](docs/images/wiring-dev-sht31.svg)

| DevKit V1 | SHT31 | Kabel |
| :--- | :--- | :--- |
| 3V3 | VIN / VCC | Merah |
| GPIO 21 | SDA | Kuning |
| GPIO 22 | SCL | Biru |
| GND | GND | Hitam |

**Catatan pemasangan**
- DHT22 putih 4 kaki tanpa papan modul memerlukan resistor pull-up **10 kΩ** antara VCC (3.3V) dan DATA. Kaki ke-3 dibiarkan kosong.
- Jauhkan sensor 3–5 cm dari ESP32 dan layar supaya panasnya tidak memengaruhi pembacaan.
- Versi interaktif yang bisa dicetak ada di `docs/wiring-diagram.html`, atau tab **Wiring & Panduan** di dashboard.

## Instalasi Server

Kebutuhan: PHP 8.0+ dengan `pdo_mysql` dan `mbstring`, serta MySQL 5.7+ atau MariaDB 10.3+. Contoh berikut memakai [Laragon](https://laragon.org) di Windows.

1. Unduh proyek ke folder web:
   ```bash
   cd C:\laragon\www
   git clone https://github.com/anothernw/pemantauan-suhu.git
   ```
2. Jalankan Laragon, lalu klik **Start All**.
3. Bila MySQL Anda tidak memakai `root` tanpa password, salin `config/config.example.php` menjadi `config/config.local.php` lalu isi kredensialnya.
4. Dari PC server, buka `http://localhost/pemantauan-suhu/database/install.php`. Setelah memperbarui kode, buka lagi halaman ini; data lama tidak dihapus.
5. Lanjut ke halaman login dan buat akun admin. Akun pertama hanya bisa dibuat dari PC server.
6. Ganti **Device API Key** di tab **Pengaturan**.

Izinkan TCP port 80 di Windows Firewall agar ESP32 bisa menjangkau server. Langkah rinci, Task Scheduler, dan pemecahan masalah: [docs/INSTALASI.md](docs/INSTALASI.md).

## Instalasi Firmware

1. Di Arduino IDE 2.x, pasang board **esp32** (Espressif) dan library berikut:

   | Library | Dipakai untuk |
   | :--- | :--- |
   | WiFiManager (tzapu), ArduinoJson | Semua varian |
   | DHT sensor library, Adafruit Unified Sensor | Sensor DHT22 |
   | Adafruit SHT31 Library | Sensor SHT31 |
   | TFT_eSPI, XPT2046_Touchscreen | Varian layar sentuh |

2. Khusus layar sentuh: salin isi `firmware/esp32_touchscreen/User_Setup_CYD.h` ke `Documents/Arduino/libraries/TFT_eSPI/User_Setup.h`.
3. Buka sketch sesuai varian, lalu pilih sensor di `config.h`.
4. Pilih board **ESP32 Dev Module**, lalu upload.
5. Hubungkan HP ke WiFi `ThermoGuard-Touch-Setup` atau `ThermoGuard-Node-Setup` (password `12345678`), lalu buka `http://192.168.4.1`. Isi WiFi 2,4 GHz, URL server, API key, dan kode ruangan.

Contoh URL server: `http://192.168.1.10/pemantauan-suhu/api/ingest.php`

## Penggunaan

| Kebutuhan | Caranya |
| :--- | :--- |
| Menambah ruangan | Otomatis saat perangkat dengan kode baru mengirim data, atau lewat tab **Ruangan & Perangkat** |
| Mengubah batas suhu | Tab **Ruangan & Perangkat** → Edit |
| Mengganti WiFi | Layar sentuh: SET → SETUP WIFI. Standalone: tahan tombol BOOT 3 detik |
| Mencoba tanpa alat | Tombol **Uji Simulasi**; hanya untuk ruangan yang belum punya data asli |
| Lupa password | `php database/reset_password.php` di PC server |

## API Perangkat

`POST api/ingest.php` dengan header `X-API-Key`:

```json
{
  "room_code": "ruang_utama",
  "temperature": 23.4,
  "humidity": 54.2,
  "variant": "esp32_touch",
  "sensor": "DHT22",
  "rssi": -61
}
```

Kirim `"sensor_error": true` tanpa suhu dan kelembaban bila sensor gagal dibaca. Format data susulan (`backlog`) dijelaskan di awal [`api/ingest.php`](api/ingest.php).

## Keamanan

Sistem ini dirancang untuk **jaringan lokal**. Jangan membukanya langsung ke internet.

- **Ganti API key bawaan** (`thermo-key-2026`) di dashboard dan di setiap perangkat. Nilai bawaan ini tertulis di repo publik.
- Ganti juga password portal, `AP_PORTAL_PASS` di `config.h`, sebelum upload firmware.
- Perangkat mengirim data lewat HTTP tanpa enkripsi.
- Jangan commit `config/config.local.php`; file ini sudah ada di `.gitignore`.

## Batasan

- Firmware 2.3.0 sudah diuji logikanya di komputer, tetapi **belum diuji di perangkat fisik**.
- Alert hanya tampil di dashboard; belum ada notifikasi ke HP.
- Data susulan disimpan di RAM, jadi hilang bila ESP32 mati listrik.
- Alert offline diperiksa saat dashboard terbuka, saat perangkat lain mengirim data, atau oleh Task Scheduler. Aktifkan Task Scheduler bila hanya ada satu perangkat.
- Akurasi mengikuti sensor. Bandingkan dengan alat terkalibrasi sebelum dipakai untuk pencatatan resmi.

## Struktur Proyek

```text
pemantauan-suhu/
├── index.php                       # Web Dashboard utama
├── login.php / logout.php          # Login dashboard & pembuatan akun admin pertama
├── report_print.php                # Halaman cetak laporan formal / Save as PDF
├── config/
│   ├── auth.php                    # Sesi login, CSRF, pembatasan akses
│   ├── alerts.php                  # Buka/tutup alert otomatis
│   ├── config.php                  # Koneksi PDO MySQL & helper aplikasi
│   └── config.example.php          # Contoh config.local.php (kredensial database server)
├── database/
│   ├── schema.sql                  # Skema tabel MySQL + data awal ruangan
│   ├── install.php                 # Installer & pembaruan database (Web di PC server / CLI)
│   └── reset_password.php          # Ganti password lewat terminal
├── api/
│   ├── ingest.php                  # Endpoint penerima data JSON dari ESP32
│   ├── dashboard.php               # Data realtime dashboard & ringkasan KPI
│   ├── history.php                 # Data grafik & riwayat berkala/jadwal
│   ├── rooms.php                   # CRUD ruangan & ambang batas
│   ├── alerts.php                  # Daftar & konfirmasi peringatan (Alert)
│   ├── settings.php                # Pengaturan sistem, API key & jadwal log
│   ├── export.php                  # Ekspor CSV/Excel
│   └── simulate.php                # Simulator data uji coba
├── cron/
│   └── record_schedule.php         # Script Windows Task Scheduler / Cron jadwal
├── assets/
│   ├── css/app.css                 # Styling responsif (berjalan penuh offline)
│   ├── js/app.js                   # Logika dashboard interaktif
│   └── vendor/                     # Chart.js 4.4.3 (lokal, tanpa internet)
├── firmware/
│   ├── esp32_touchscreen/          # Varian A: ESP32-2432S028R (CYD 2.8" Touch)
│   │   ├── esp32_touchscreen.ino
│   │   ├── config.h
│   │   └── User_Setup_CYD.h
│   └── esp32_standalone/           # Varian B: ESP32 DevKit V1 (Headless)
│       ├── esp32_standalone.ino
│       └── config.h
└── docs/
    ├── images/                     # Gambar README (tangkapan layar & diagram SVG)
    ├── wiring-diagram.html         # Wiring diagram interaktif, bisa dicetak
    ├── PERANGKAT_DAN_BOM.md        # Daftar perangkat keras & perbandingan sensor
    └── INSTALASI.md                # Panduan instalasi lengkap step-by-step
```

## Lisensi

Dirilis dengan [lisensi MIT](LICENSE). Chart.js di `assets/vendor` juga berlisensi MIT, lihat [chart-LICENSE.md](assets/vendor/chart-LICENSE.md).
