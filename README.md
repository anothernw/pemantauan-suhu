# ThermoGuard IoT — Sistem Pemantauan Suhu & Kelembaban Berbasis ESP32

Produk mandiri (*standalone*) pemantauan suhu dan kelembaban multi-ruangan secara **real-time** berbasis **ESP32** dengan **Web Dashboard PHP Native + MySQL (Laragon)**. Mendukung dua varian perangkat keras sekaligus: **ESP32 Layar Sentuh (CYD 2.8" TFT)** dan **ESP32 Standalone (DevKit V1 tanpa layar)**, serta fleksibel menggunakan sensor **DHT22** maupun **SHT31**.

---

## Fitur Utama

- **Dual Varian Hardware ESP32**:
  - **Varian A (`firmware/esp32_touchscreen/`)**: Board ESP32-2432S028R (CYD 2.8" TFT Touchscreen) dengan UI 4 halaman, kalibrasi offset langsung di layar, status server/WiFi, jam NTP, dan sinkronisasi batas ambang otomatis dari server.
  - **Varian B (`firmware/esp32_standalone/`)**: Board ESP32 DevKit V1 tanpa layar (hemat biaya), indikator LED status, tombol `BOOT` 3 detik untuk setup ulang.
- **Multi-Sensor (`#define`)**: Mendukung **DHT22** dan **SHT31 (I2C)** cukup dengan mengubah satu baris di `config.h`.
- **Konfigurasi Tanpa Flash Ulang**: Captive Portal (`WiFiManager`) + penyimpanan NVS (`Preferences`) untuk mengatur WiFi, Server URL, API Key, Kode Ruangan, dan Kalibrasi dari HP/browser.
- **Web Dashboard Lengkap**:
  - Pemantauan **Realtime** semua ruangan + status **Online/Offline**, kekuatan sinyal WiFi (RSSI), dan info varian/sensor.
  - **Grafik Tren & Riwayat** (Log berkala per interval + Log jadwal tetap mis. `08:00` & `14:00`).
  - **Manajemen Ruangan & Ambang Batas (Min/Max)** dengan peringatan (**Alert**) otomatis: suhu/kelembaban di luar batas, perangkat offline, dan sensor rusak. Alert ditutup sendiri saat kondisi normal kembali.
  - **Ekspor Laporan** ke **Excel / CSV (UTF-8)** dan **Halaman Cetak / PDF** formal dengan kolom tanda tangan.
  - **Wiring Diagram SVG Interaktif** terintegrasi langsung di dalam aplikasi.

---

## Perilaku Penting

- **Server/WiFi mati**: ESP32 menyimpan 1 data tiap 5 menit di RAM (maks. 48 jam) dan mengirimnya saat tersambung lagi. Data ini hilang bila ESP32 ikut mati listrik.
- **Log berkala** dicatat tiap interval, ditambah saat status berubah atau lonjakan memburuk.
- **Alert offline** diperiksa saat dashboard terbuka, saat perangkat lain mengirim data, atau oleh Task Scheduler. Aktifkan Task Scheduler bila hanya ada satu perangkat.
- **Alert hanya tampil di dashboard**; belum ada notifikasi ke HP.

---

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
    ├── wiring-diagram.html         # Wiring diagram visual SVG (4 kombinasi)
    ├── PERANGKAT_DAN_BOM.md        # Daftar perangkat keras & perbandingan sensor
    └── INSTALASI.md                # Panduan instalasi lengkap step-by-step
```

---

## Mulai Cepat (Quick Start)

1. Jalankan **Laragon (Start All)**.
2. Instal database melalui browser: `http://localhost/pemantauan-suhu/database/install.php` atau jalankan `php database/install.php`.
3. Buka Web Dashboard: `http://localhost/pemantauan-suhu/` dan buat akun admin pertama (harus dari PC server).
4. Klik **Uji Simulasi** untuk melihat tampilan data realtime, grafik, dan alert (data simulasi tidak masuk laporan).
5. Ikuti panduan perangkat keras & flashing ESP32 di [`docs/INSTALASI.md`](docs/INSTALASI.md) dan [`docs/wiring-diagram.html`](docs/wiring-diagram.html).
