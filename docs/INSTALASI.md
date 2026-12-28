# Panduan Instalasi Lengkap — ThermoGuard IoT

Panduan ini mencakup instalasi dari nol: **Server Web & Database (Laragon)**, **Arduino IDE & Library ESP32**, **Upload Firmware (Varian Layar Sentuh & Standalone)**, **Konfigurasi Captive Portal**, hingga **Penjadwalan Laporan Otomatis**.

---

## Tahap 1: Instalasi Server Web & Database (Laragon)

1. Pastikan folder proyek berada di:
   ```text
   C:\laragon\www\pemantauan-suhu
   ```
2. Buka **Laragon**, klik **Start All** agar layanan **Apache** dan **MySQL** berjalan.
3. Bawaan Laragon (host `127.0.0.1`, user `root`, tanpa password, database `pemantauan_suhu`) langsung bisa dipakai. Bila berbeda, salin `config/config.example.php` menjadi `config/config.local.php` lalu sesuaikan.
4. Buat database & seluruh tabel secara otomatis dengan salah satu cara berikut:
   - **Cara Otomatis via Browser**: buka `http://localhost/pemantauan-suhu/database/install.php`
   - **Cara Otomatis via Terminal**:
     ```powershell
     cd C:\laragon\www\pemantauan-suhu
     php database/install.php
     ```
   - **Cara Manual (HeidiSQL / phpMyAdmin)**: import file `database/schema.sql`.
5. Buka dashboard di browser:
   ```text
   http://localhost/pemantauan-suhu/
   ```
6. Buat **akun admin pertama** saat diminta. Langkah ini hanya bisa dilakukan dari PC server. Lupa password: jalankan `php database/reset_password.php`.
7. Klik tombol **Uji Simulasi** di kanan atas untuk memastikan dashboard, grafik, dan peringatan berjalan normal sebelum menyalakan perangkat keras. Data simulasi tidak masuk laporan.

### Cek IP LAN Server & Firewall Windows (Wajib agar ESP32 bisa mengirim data)
1. Buka PowerShell / CMD di PC server dan jalankan:
   ```powershell
   ipconfig
   ```
   Catat **IPv4 Address** pada adapter WiFi/Ethernet (misal: `192.168.1.10`).
2. Pastikan URL endpoint berikut bisa diakses dari HP yang terhubung ke WiFi yang sama:
   ```text
   http://192.168.1.10/pemantauan-suhu/login.php
   ```
3. Jika dari HP tidak bisa diakses (timeout), buka **Windows Defender Firewall -> Inbound Rules -> New Rule -> Port -> TCP Port 80 -> Allow the connection** (untuk profil Private/Domain).

---

## Tahap 2: Persiapan Arduino IDE & Board ESP32

1. Unduh dan instal **Arduino IDE 2.x** dari situs resmi Arduino.
2. Tambahkan URL board ESP32 di menu **File -> Preferences -> Additional Boards Manager URLs**:
   ```text
   https://raw.githubusercontent.com/espressif/arduino-esp32/gh-pages/package_esp32_index.json
   ```
3. Buka **Tools -> Board -> Boards Manager**, cari `esp32` oleh **Espressif Systems**, lalu klik **Install** (disarankan versi `2.0.17` atau `3.0.x`).
4. Instal driver USB-to-Serial jika port COM belum terdeteksi di Device Manager:
   - **CH340** (umum pada CYD dan beberapa DevKit)
   - **CP210x** (umum pada ESP32 DevKit V1)

---

## Tahap 3: Instalasi Library Wajib

Buka **Sketch -> Include Library -> Manage Libraries**, lalu cari dan instal library berikut:

| Library | Penulis | Varian A (Touch) | Varian B (Standalone) |
| :--- | :--- | :-: | :-: |
| `WiFiManager` | tzapu | Wajib | Wajib |
| `ArduinoJson` | Benoit Blanchon (v6 atau v7) | Wajib | Wajib |
| `DHT sensor library` | Adafruit (beserta `Adafruit Unified Sensor`) | Jika pakai DHT22 | Jika pakai DHT22 |
| `Adafruit SHT31 Library` | Adafruit (beserta `Adafruit BusIO`) | Jika pakai SHT31 | Jika pakai SHT31 |
| `TFT_eSPI` | Bodmer | **Wajib** | Tidak perlu |
| `XPT2046_Touchscreen` | Paul Stoffregen | **Wajib** | Tidak perlu |

### Konfigurasi Khusus `TFT_eSPI` (Hanya untuk Varian A — Layar Sentuh CYD)
1. Buka folder library Arduino di komputer Anda:
   ```text
   Documents\Arduino\libraries\TFT_eSPI\
   ```
2. Backup file `User_Setup.h` yang lama, lalu **salin isi** dari file proyek:
   ```text
   firmware\esp32_touchscreen\User_Setup_CYD.h
   ```
   ke dalam `Documents\Arduino\libraries\TFT_eSPI\User_Setup.h`.
3. *Catatan*: Jika board CYD Anda adalah varian 2-USB (USB-C + Micro-USB) dan layar tampil gelap/terbalik, ubah `#define ILI9341_2_DRIVER` menjadi `#define ST7789_DRIVER` di `User_Setup.h`.

---

## Tahap 4: Merakit Wiring & Upload Firmware

1. Rakit kabel sensor sesuai diagram pada **`docs/wiring-diagram.html`** (bisa juga dibuka langsung lewat tab **Wiring & Panduan** di Web Dashboard).
2. Buka sketch sesuai varian perangkat:
   - **Varian A (Layar Sentuh)**: `firmware/esp32_touchscreen/esp32_touchscreen.ino`
   - **Varian B (Standalone)**: `firmware/esp32_standalone/esp32_standalone.ino`
3. Buka tab **`config.h`** di Arduino IDE dan pilih jenis sensor yang dipasang:
   ```cpp
   // Untuk sensor DHT22:
   #define SENSOR_TYPE_DHT22
   // #define SENSOR_TYPE_SHT31

   // Atau untuk sensor SHT31:
   // #define SENSOR_TYPE_DHT22
   #define SENSOR_TYPE_SHT31
   ```
4. Pilih board di **Tools -> Board -> ESP32 Arduino -> ESP32 Dev Module**, pilih **Port COM** yang sesuai, lalu klik **Upload**.

---

## Tahap 5: Konfigurasi WiFi & Ruangan via Captive Portal (Tanpa Kabel USB)

Setelah firmware terpasang, Anda **tidak perlu upload ulang kode** saat memindahkan perangkat ke ruangan lain atau mengganti password WiFi:

1. Nyalakan ESP32. Pada penggunaan pertama (belum ada WiFi tersimpan), perangkat otomatis membuka hotspot Access Point:
   - Varian A (Touch): SSID **`ThermoGuard-Touch-Setup`** | Password: **`12345678`**
   - Varian B (Standalone): SSID **`ThermoGuard-Node-Setup`** | Password: **`12345678`** (LED biru menyala terus)
2. Hubungkan HP atau laptop ke hotspot tersebut, lalu buka browser ke **`http://192.168.4.1`** (biasanya muncul otomatis).
3. Klik **Configure WiFi**, pilih jaringan WiFi 2.4 GHz ruangan, lalu isi kolom:
   - **Server Ingest URL**: `http://<IP-SERVER-LARAGON>/pemantauan-suhu/api/ingest.php`
   - **Device API Key**: `thermo-key-2026` (sesuai tab **Pengaturan** di Web Dashboard)
   - **Kode Ruangan**: contoh `ruang_utama`, `ruang_penyimpanan`, atau kode baru (akan terdaftar otomatis di dashboard!)
   - **Nama Ruangan**: contoh `Ruang Utama`
   - *(Khusus Varian B)*: Anda juga bisa mengisi **Offset Kalibrasi Suhu & Kelembaban** di formulir yang sama.
4. Klik **Save**. Perangkat akan terhubung ke WiFi, menyinkronkan jam NTP, dan langsung tampil **ONLINE** di Web Dashboard dalam 10 detik.

> Bila WiFi tersimpan sedang tidak tersedia, perangkat **tidak** membuka portal. Pemantauan tetap berjalan dan WiFi disambung ulang di latar belakang. Untuk mengganti WiFi, buka portal secara manual seperti di bawah.

### Membuka Ulang Portal Konfigurasi Kapan Saja
- **Varian A (Layar Sentuh)**: ketuk tombol **`SET`** (kiri atas) -> ketuk **`SETUP WIFI`**.
- **Varian B (Standalone)**: tekan dan **tahan tombol `BOOT` (GPIO 0) selama 3 detik** hingga LED biru menyala terus.

---

## Tahap 6: Pencatatan Jadwal Tetap (08:00 & 14:00)

Sistem mendukung **dua mekanisme sekaligus** agar jadwal pencatatan harian tidak pernah terlewat:
1. **Otomatis saat ESP32 mengirim data** (aktif secara bawaan): selama perangkat aktif mengirim data pada rentang jendela jadwal (misal `08:00–08:15` dan `14:00–14:15`), `api/ingest.php` otomatis mencatat tepat 1 kali ke tabel `scheduled_logs`.
2. **Windows Task Scheduler (Opsional, sebagai cadangan)**:
   - Buka **Task Scheduler** -> **Create Basic Task** -> beri nama `ThermoGuard Schedule`.
   - Trigger: **Daily**, repeat task every **5 minutes** for a duration of **Indefinitely**.
   - Action: **Start a program**:
     - Program: `C:\laragon\bin\php\php-8.3.16-Win32-vs16-x64\php.exe` *(sesuaikan versi PHP Laragon Anda)*
     - Arguments: `C:\laragon\www\pemantauan-suhu\cron\record_schedule.php`

---

## Tahap 7: Troubleshooting Umum

| Gejala | Penyebab Umum | Solusi |
| :--- | :--- | :--- |
| Layar CYD berfungsi tetapi sentuhan tidak | `USE_HSPI_PORT` tidak aktif, sehingga layar dan touch berebut VSPI | Pastikan `User_Setup.h` disalin dari `User_Setup_CYD.h` terbaru, lalu upload ulang |
| Layar CYD putih / blank | `User_Setup.h` di `TFT_eSPI` belum diganti atau driver salah | Salin `User_Setup_CYD.h` ke folder library `TFT_eSPI`; coba ganti `ILI9341_2_DRIVER` ke `ST7789_DRIVER` |
| Sensor tampil `SENSOR ERROR` | Salah `#define` sensor, kabel terbalik, atau DHT22 4-pin tanpa pull-up | Cek `config.h`, pastikan VCC ke `3.3V`, cek kabel CN1 (`IO27`/`IO22`) atau DevKit (`IO4`/`IO21`/`IO22`) |
| Status `NO SRV` / HTTP `-1` | Windows Firewall memblokir port 80 atau IP server berubah | Izinkan TCP Port 80 di Firewall Windows; cek `ipconfig` & set IP statis di router |
| HTTP `401` di Serial Monitor | API Key di ESP32 berbeda dengan di Web Dashboard | Samakan `Device API Key` di Captive Portal dan tab **Pengaturan** dashboard |
| Jam tampil `--:--:--` | Jaringan lokal tidak memiliki akses internet ke server NTP | Normal jika LAN benar-benar offline (data di server tetap memakai waktu PC server `Asia/Jakarta`) |
