<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/auth.php';

requireLoginPage();
$csrf = csrfToken();

$serverUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
    . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\')
    . '/api/ingest.php';
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
  <title>ThermoGuard IoT — Pemantauan Suhu &amp; Kelembaban ESP32</title>
  <link rel="stylesheet" href="assets/css/app.css">
  <script src="assets/vendor/chart-4.4.3.umd.js" defer></script>
</head>
<body>
  <div class="layout">
    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
      <div class="brand">
        <div class="brand-icon">TG</div>
        <div>
          <div class="brand-title" id="brandSiteName">ThermoGuard IoT</div>
          <div class="brand-sub">ESP32 Multi-Room Monitor</div>
        </div>
      </div>

      <nav class="nav">
        <button class="nav-item active" data-tab="realtime">
          <span class="nav-left"><span>&#9673;</span> Dashboard Realtime</span>
        </button>
        <button class="nav-item" data-tab="history">
          <span class="nav-left"><span>&#9783;</span> Grafik &amp; Riwayat</span>
        </button>
        <button class="nav-item" data-tab="alerts">
          <span class="nav-left"><span>&#9888;</span> Peringatan (Alert)</span>
          <span class="nav-badge" id="navAlertBadge" style="display:none;">0</span>
        </button>
        <button class="nav-item" data-tab="rooms">
          <span class="nav-left"><span>&#9635;</span> Ruangan &amp; Perangkat</span>
        </button>
        <button class="nav-item" data-tab="reports">
          <span class="nav-left"><span>&#128196;</span> Laporan &amp; Ekspor</span>
        </button>
        <button class="nav-item" data-tab="settings">
          <span class="nav-left"><span>&#9881;</span> Pengaturan</span>
        </button>
        <button class="nav-item" data-tab="docs">
          <span class="nav-left"><span>&#128268;</span> Wiring &amp; Panduan</span>
        </button>
      </nav>

      <div class="sidebar-footer">
        <div>Versi <?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?> &bull; Standalone</div>
        <div style="margin-top:4px;">ESP32 Touch &amp; Standalone</div>
      </div>
    </aside>

    <!-- Main -->
    <div class="main">
      <header class="topbar">
        <div class="topbar-left">
          <button class="menu-toggle" id="menuToggle" aria-label="Menu">&#9776;</button>
          <div>
            <div class="page-title" id="pageTitle">Dashboard Realtime</div>
            <div class="page-subtitle" id="institutionSubtitle">Memuat informasi sistem...</div>
          </div>
        </div>

        <div class="topbar-right">
          <span class="live-pill"><span class="live-dot"></span> <span id="serverClock">--:--:--</span></span>
          <button class="btn btn-secondary btn-sm" id="btnSimulate" title="Kirim data uji coba untuk ruangan yang belum punya data perangkat asli">Uji Simulasi</button>
          <button class="btn btn-primary btn-sm" id="btnRefresh">Muat Ulang</button>
          <form method="post" action="logout.php" style="display:inline;">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="btn btn-secondary btn-sm">Keluar</button>
          </form>
        </div>
      </header>

      <main class="content">
        <!-- Setup Warning Banner (jika DB belum diinstal) -->
        <div class="setup-banner" id="setupBanner" style="display:none;">
          <h3 style="margin-bottom:6px;">Database Belum Terinstal</h3>
          <p style="font-size:13px;color:#78350f;margin-bottom:12px;" id="setupErrorText"></p>
          <a href="database/install.php" class="btn btn-primary">Jalankan Installer Database Otomatis</a>
        </div>

        <!-- TAB 1: REALTIME -->
        <section class="tab-panel active" id="tab-realtime">
          <div id="activeAlertBanner" style="display:none;"></div>

          <div class="kpi-grid">
            <div class="kpi-card">
              <div class="kpi-label">Perangkat Online</div>
              <div class="kpi-value" id="kpiOnline">-</div>
              <div class="kpi-sub" id="kpiTotalRooms">dari - ruangan aktif</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">Rata-rata Suhu</div>
              <div class="kpi-value" id="kpiAvgTemp">-</div>
              <div class="kpi-sub">Ruangan online saat ini</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">Rata-rata Kelembaban</div>
              <div class="kpi-value" id="kpiAvgHumi">-</div>
              <div class="kpi-sub">Ruangan online saat ini</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">Peringatan Aktif</div>
              <div class="kpi-value" id="kpiAlerts" style="color:var(--red);">0</div>
              <div class="kpi-sub" id="kpiScheduleInfo">Jadwal log: -</div>
            </div>
          </div>

          <div class="rooms-grid" id="roomsGrid">
            <div class="card">Memuat data ruangan...</div>
          </div>
        </section>

        <!-- TAB 2: GRAFIK & RIWAYAT -->
        <section class="tab-panel" id="tab-history">
          <div class="card">
            <div class="card-header">
              <div class="card-title">Filter Grafik &amp; Riwayat</div>
            </div>
            <div class="filter-bar">
              <div class="field">
                <label>Ruangan</label>
                <select class="select" id="histRoom"></select>
              </div>
              <div class="field">
                <label>Jenis Log</label>
                <select class="select" id="histMode">
                  <option value="readings">Log Berkala (Interval)</option>
                  <option value="scheduled">Log Jadwal Tetap (08:00 / 14:00)</option>
                </select>
              </div>
              <div class="field">
                <label>Dari Tanggal</label>
                <input type="date" class="input" id="histFrom">
              </div>
              <div class="field">
                <label>Sampai Tanggal</label>
                <input type="date" class="input" id="histTo">
              </div>
              <button class="btn btn-primary" id="btnLoadHistory">Tampilkan</button>
            </div>

            <div class="kpi-grid" style="margin-bottom:0;">
              <div class="kpi-card"><div class="kpi-label">Suhu Min / Rata / Maks</div><div class="kpi-value" style="font-size:20px;" id="statTemp">-</div></div>
              <div class="kpi-card"><div class="kpi-label">Kelembaban Min / Rata / Maks</div><div class="kpi-value" style="font-size:20px;" id="statHumi">-</div></div>
              <div class="kpi-card"><div class="kpi-label">Jumlah Data</div><div class="kpi-value" style="font-size:20px;" id="statCount">0</div></div>
            </div>
          </div>

          <div class="card">
            <div class="card-header">
              <div class="card-title">Grafik Tren Suhu &amp; Kelembaban</div>
            </div>
            <div class="page-subtitle" id="historyNotice" style="display:none;color:var(--red);"></div>
            <div class="chart-wrap">
              <canvas id="historyChart"></canvas>
            </div>
          </div>

          <div class="card">
            <div class="card-header">
              <div class="card-title">Tabel Data Riwayat</div>
            </div>
            <div class="table-wrap">
              <table>
                <thead id="historyTableHead"></thead>
                <tbody id="historyTableBody"></tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- TAB 3: PERINGATAN -->
        <section class="tab-panel" id="tab-alerts">
          <div class="card">
            <div class="card-header">
              <div class="card-title">Riwayat Peringatan (Alert)</div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <select class="select" id="alertFilter">
                  <option value="all">Semua Peringatan</option>
                  <option value="active">Masih Berlangsung</option>
                  <option value="unacknowledged">Belum Dilihat</option>
                  <option value="resolved">Sudah Normal</option>
                </select>
                <button class="btn btn-secondary btn-sm" id="btnAckAll">Tandai Semua Dilihat</button>
              </div>
            </div>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Waktu</th>
                    <th>Ruangan</th>
                    <th>Parameter</th>
                    <th>Nilai / Batas</th>
                    <th>Pesan</th>
                    <th>Status</th>
                    <th>Aksi</th>
                  </tr>
                </thead>
                <tbody id="alertsTableBody"></tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- TAB 4: MANAJEMEN RUANGAN -->
        <section class="tab-panel" id="tab-rooms">
          <div class="card">
            <div class="card-header">
              <div>
                <div class="card-title">Daftar Ruangan &amp; Ambang Batas</div>
                <div class="page-subtitle">Gunakan <strong>Kode Ruangan</strong> di bawah ini saat konfigurasi Captive Portal ESP32.</div>
              </div>
              <button class="btn btn-primary" id="btnAddRoom">+ Tambah Ruangan</button>
            </div>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Kode Ruangan</th>
                    <th>Nama Ruangan</th>
                    <th>Varian ESP32</th>
                    <th>Sensor</th>
                    <th>Batas Suhu (°C)</th>
                    <th>Batas Kelembaban (%)</th>
                    <th>IP / Firmware</th>
                    <th>Aksi</th>
                  </tr>
                </thead>
                <tbody id="roomsTableBody"></tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-header">
              <div class="card-title">Parameter Koneksi ESP32 (Captive Portal)</div>
            </div>
            <div class="code-box" id="espConfigHint">
Server URL : <?= htmlspecialchars($serverUrl, ENT_QUOTES, 'UTF-8') ?>

API Key    : (lihat tab Pengaturan)
Room Code  : sesuai kolom "Kode Ruangan" pada tabel di atas (contoh: ruang_utama)
            </div>
          </div>
        </section>

        <!-- TAB 5: LAPORAN & EKSPOR -->
        <section class="tab-panel" id="tab-reports">
          <div class="card">
            <div class="card-header">
              <div class="card-title">Ekspor &amp; Cetak Laporan Pemantauan</div>
            </div>
            <div class="form-grid" style="margin-bottom:18px;">
              <div class="field">
                <label>Ruangan</label>
                <select class="select" id="repRoom"></select>
              </div>
              <div class="field">
                <label>Jenis Laporan</label>
                <select class="select" id="repMode">
                  <option value="scheduled">Laporan Jadwal Tetap (08:00 &amp; 14:00)</option>
                  <option value="readings">Laporan Log Berkala Lengkap</option>
                </select>
              </div>
              <div class="field">
                <label>Dari Tanggal</label>
                <input type="date" class="input" id="repFrom">
              </div>
              <div class="field">
                <label>Sampai Tanggal</label>
                <input type="date" class="input" id="repTo">
              </div>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
              <button class="btn btn-primary" id="btnExportCsv">&#11015; Unduh Excel / CSV</button>
              <button class="btn btn-secondary" id="btnPrintPdf">&#128424; Buka Halaman Cetak / Simpan PDF</button>
            </div>
          </div>
        </section>

        <!-- TAB 6: PENGATURAN -->
        <section class="tab-panel" id="tab-settings">
          <div class="card">
            <div class="card-header">
              <div class="card-title">Pengaturan Sistem &amp; Pencatatan Otomatis</div>
            </div>
            <form id="settingsForm">
              <div class="form-grid">
                <div class="field">
                  <label>Nama Aplikasi</label>
                  <input type="text" class="input" name="site_name" required>
                </div>
                <div class="field">
                  <label>Nama Instansi / Unit (Header Laporan)</label>
                  <input type="text" class="input" name="institution_name" required>
                </div>
                <div class="field">
                  <label>Device API Key (kosongkan jika tanpa proteksi)</label>
                  <input type="text" class="input" name="device_api_key">
                </div>
                <div class="field">
                  <label>Timeout Offline Perangkat (detik)</label>
                  <input type="number" class="input" name="offline_timeout_sec" min="15" max="3600" required>
                </div>
                <div class="field">
                  <label>Interval Simpan Log Grafik (menit)</label>
                  <input type="number" class="input" name="log_interval_min" min="1" max="1440" required>
                </div>
                <div class="field">
                  <label>Jadwal Pencatatan Tetap (pisahkan koma, format HH:MM)</label>
                  <input type="text" class="input" name="schedule_times" placeholder="08:00,14:00" required>
                </div>
                <div class="field">
                  <label>Toleransi Jendela Jadwal (menit)</label>
                  <input type="number" class="input" name="schedule_window_min" min="1" max="59" required>
                </div>
              </div>
              <div style="margin-top:18px;">
                <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
              </div>
            </form>
          </div>
        </section>

        <!-- TAB 7: WIRING & PANDUAN -->
        <section class="tab-panel" id="tab-docs">
          <div class="card">
            <div class="card-header">
              <div>
                <div class="card-title">Wiring Diagram, Daftar Perangkat &amp; Panduan Instalasi</div>
                <div class="page-subtitle">Mendukung 2 varian perangkat keras: ESP32 Layar Sentuh (CYD 2.8") dan ESP32 Standalone (DevKit V1), dengan sensor DHT22 atau SHT31.</div>
              </div>
              <a href="docs/wiring-diagram.html" target="_blank" class="btn btn-primary">Buka Wiring Diagram Fullscreen / Cetak</a>
            </div>
            <iframe src="docs/wiring-diagram.html" style="width:100%;height:760px;border:1px solid var(--border);border-radius:12px;background:#fff;"></iframe>
          </div>
        </section>
      </main>
    </div>
  </div>

  <!-- Modal Tambah/Edit Ruangan -->
  <div class="modal-backdrop" id="roomModal">
    <div class="modal">
      <div class="card-header" style="margin-bottom:12px;">
        <div class="card-title" id="roomModalTitle">Tambah Ruangan</div>
        <button class="btn btn-secondary btn-sm" id="btnCloseRoomModal">&times;</button>
      </div>
      <form id="roomForm">
        <input type="hidden" name="id" id="roomId">
        <div class="form-grid">
          <div class="field">
            <label>Kode Ruangan (unik, tanpa spasi)</label>
            <input type="text" class="input" name="code" id="roomCode" placeholder="ruang_farmasi" required>
          </div>
          <div class="field">
            <label>Nama Ruangan</label>
            <input type="text" class="input" name="name" id="roomName" placeholder="Ruang Farmasi" required>
          </div>
          <div class="field">
            <label>Varian Perangkat ESP32</label>
            <select class="select" name="device_variant" id="roomVariant">
              <option value="esp32_touch">ESP32 Layar Sentuh (CYD 2.8")</option>
              <option value="esp32_standalone">ESP32 Standalone (Tanpa Layar)</option>
              <option value="other">Lainnya</option>
            </select>
          </div>
          <div class="field">
            <label>Sensor Suhu &amp; Kelembaban</label>
            <select class="select" name="sensor_type" id="roomSensor">
              <option value="DHT22">DHT22 (AM2302)</option>
              <option value="SHT31">SHT31 (I2C Presisi Tinggi)</option>
              <option value="OTHER">Lainnya</option>
            </select>
          </div>
          <div class="field">
            <label>Batas Suhu Min (°C)</label>
            <input type="number" step="0.1" class="input" name="temp_min" id="roomTempMin" value="18.0" required>
          </div>
          <div class="field">
            <label>Batas Suhu Maks (°C)</label>
            <input type="number" step="0.1" class="input" name="temp_max" id="roomTempMax" value="25.0" required>
          </div>
          <div class="field">
            <label>Batas Kelembaban Min (%)</label>
            <input type="number" step="0.1" class="input" name="humi_min" id="roomHumiMin" value="40.0" required>
          </div>
          <div class="field">
            <label>Batas Kelembaban Maks (%)</label>
            <input type="number" step="0.1" class="input" name="humi_max" id="roomHumiMax" value="65.0" required>
          </div>
        </div>
        <div class="field" style="margin-top:12px;">
          <label>Keterangan Lokasi</label>
          <input type="text" class="input" name="description" id="roomDesc" placeholder="Lantai 1, dekat panel distribusi">
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:18px;">
          <button type="button" class="btn btn-secondary" id="btnCancelRoom">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan Ruangan</button>
        </div>
      </form>
    </div>
  </div>

  <div class="toast" id="toast"></div>
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
