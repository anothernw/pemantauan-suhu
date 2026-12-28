# Daftar Perangkat Keras (Bill of Materials / BOM)

ThermoGuard IoT mendukung **dua varian perangkat keras ESP32** yang dapat dikombinasikan bebas dalam satu jaringan Web Dashboard yang sama. Misalnya: ruangan utama memakai **Varian A (Layar Sentuh)** agar petugas bisa melihat suhu langsung di dinding, sedangkan gudang/panel memakai **Varian B (Standalone)** agar lebih hemat biaya.

---

## 1. Perbandingan Varian Perangkat

| Aspek | Varian A — ESP32 Layar Sentuh (CYD) | Varian B — ESP32 Standalone (DevKit) |
| :--- | :--- | :--- |
| **Board Utama** | ESP32-2432S028R (*Cheap Yellow Display* 2.8" TFT Touch) | ESP32 DevKit V1 (30-pin atau 38-pin) |
| **Tampilan Lokal** | Layar sentuh warna 240×320, grafik bar, jam NTP, status | Tidak ada layar (indikator via LED biru bawaan GPIO 2) |
| **Kalibrasi Offset** | Langsung di layar sentuh (`SET -> KALIBRASI`) | Melalui Captive Portal HP (tahan tombol `BOOT` 3 detik) |
| **Koneksi Sensor** | Port **CN1** (JST 1.25mm 4-pin: `GND, IO22, IO27, 3.3V`) | Pin header standar (`3V3, GND, GPIO 4 / 21 / 22`) |
| **Konsumsi Daya** | ± 250–350 mA @ 5V (disarankan adaptor 5V 2A) | ± 80–160 mA @ 5V (adaptor 5V 1A sudah cukup) |
| **Cocok Untuk** | Ruang utama, ruang operasional, area yang dipantau petugas | Gudang, ruang penyimpanan, panel server, chiller/lemari |

---

## 2. Daftar Komponen per Unit

### A. Unit Varian A — ESP32 Layar Sentuh (CYD)
| No | Komponen | Spesifikasi / Kata Kunci Pencarian | Qty | Keterangan |
| :-: | :--- | :--- | :-: | :--- |
| 1 | Board ESP32 + TFT Touch | `ESP32-2432S028R` 2.8" ILI9341/ST7789 + XPT2046 | 1 | Sudah termasuk layar sentuh & kabel JST 1.25mm 4-pin |
| 2 | Sensor Suhu & Kelembaban | **DHT22 (AM2302) modul 3-pin** *atau* **SHT31-D I2C** | 1 | Pilih salah satu (lihat tabel perbandingan sensor di bawah) |
| 3 | Kabel Penghubung | Kabel JST MX 1.25mm 4-pin ke Female Dupont (15–30 cm) | 1 | Untuk menghubungkan port CN1 CYD ke sensor |
| 4 | Adaptor Daya + Kabel | Adaptor USB **5V 2A** + kabel Micro-USB / USB-C (sesuai board) | 1 | Gunakan kabel data (bukan kabel cas saja) saat flashing |
| 5 | Casing / Enclosure | Casing 3D-print CYD 2.8" atau box akrilik + lubang ventilasi sensor | 1 | Pisahkan posisi sensor 3–5 cm dari belakang layar |

### B. Unit Varian B — ESP32 Standalone (Tanpa Layar)
| No | Komponen | Spesifikasi / Kata Kunci Pencarian | Qty | Keterangan |
| :-: | :--- | :--- | :-: | :--- |
| 1 | Board Mikrokontroler | `ESP32 DevKit V1` (ESP-WROOM-32, 30-pin atau 38-pin) | 1 | Chip USB CP2102 atau CH340 |
| 2 | Sensor Suhu & Kelembaban | **DHT22 (AM2302) modul 3-pin** *atau* **SHT31-D I2C** | 1 | Pilih salah satu |
| 3 | Kabel Jumper | Kabel Dupont Female-to-Female 20 cm | 3–4 | 3 kabel untuk DHT22, 4 kabel untuk SHT31 |
| 4 | Adaptor Daya + Kabel | Adaptor USB **5V 1A / 2A** + kabel Micro-USB / USB-C | 1 | Untuk operasional 24 jam nonstop |
| 5 | Casing / Enclosure | Box plastik proyek X2 / X3 + ventilasi udara | 1 | Sensor sebaiknya dipasang di sisi luar/lubang ventilasi box |

---

## 3. Perbandingan Pilihan Sensor (DHT22 vs SHT31)

Firmware kedua varian sudah mendukung kedua sensor cukup dengan mengganti `#define` di `config.h`.

| Kriteria | DHT22 (AM2302) | SHT31 / SHT31-D (Sensirion) |
| :--- | :--- | :--- |
| **Antarmuka** | 1-Wire Digital (1 pin data) | I2C (2 pin: SDA & SCL) |
| **Akurasi Suhu** | ± 0.5 °C | **± 0.2 – 0.3 °C** |
| **Akurasi Kelembaban** | ± 2–5 % RH | **± 2 % RH** |
| **Stabilitas Jangka Panjang** | Baik (perlu pengecekan kalibrasi berkala) | **Sangat baik** (standar ruangan kritis/farmasi/lab) |
| **Kecepatan Baca** | 1 pembacaan per 2 detik | Sangat cepat (< 0,1 detik) |
| **Rekomendasi** | Ruangan umum / anggaran ekonomis | Ruangan kritis / penyimpanan sensitif / standar akreditasi |

---

## 4. Kebutuhan Server Lokal & Jaringan

- **PC / Mini PC Server**: Windows 10/11 dengan **Laragon** (Apache/Nginx + PHP 8.x + MySQL/MariaDB).
- **Jaringan WiFi 2.4 GHz**: ESP32 **hanya mendukung WiFi 2.4 GHz** (tidak mendukung 5 GHz). Pastikan PC server Laragon dan seluruh ESP32 berada dalam satu jaringan LAN/subnet yang sama.
- **IP Statis Server**: Sangat disarankan mengatur **DHCP Reservation / IP Statis** pada router untuk PC server (misalnya `192.168.1.10`) agar alamat server di ESP32 tidak berubah saat router restart.
