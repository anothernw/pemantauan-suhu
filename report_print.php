<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/auth.php';

requireLoginPage();

const REPORT_MAX_ROWS = 10000;

$pdo = getDb();
$settings = getAppSettings($pdo);

$roomId = isset($_GET['room_id']) && is_numeric($_GET['room_id']) ? (int) $_GET['room_id'] : 0;
$mode   = ($_GET['mode'] ?? 'scheduled') === 'readings' ? 'readings' : 'scheduled';
$from   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-6 days'));
$to     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');

$roomLabel = 'Semua Ruangan';
if ($roomId > 0) {
    $rStmt = $pdo->prepare('SELECT name, code FROM rooms WHERE id = :id');
    $rStmt->execute([':id' => $roomId]);
    $rm = $rStmt->fetch();
    if ($rm) {
        $roomLabel = $rm['name'] . ' (' . $rm['code'] . ')';
    }
}

if ($mode === 'scheduled') {
    $fromSql = 'FROM scheduled_logs d JOIN rooms r ON r.id = d.room_id WHERE d.log_date BETWEEN :from AND :to';
    $columns = 'd.log_date, d.schedule_slot, d.status, d.recorded_at';
    $order   = 'd.log_date ASC, d.schedule_slot ASC, r.name ASC';
    $params  = [':from' => $from, ':to' => $to];
} else {
    $fromSql = 'FROM readings d JOIN rooms r ON r.id = d.room_id WHERE d.is_simulated = 0 AND d.recorded_at BETWEEN :from AND :to';
    $columns = 'd.recorded_at';
    $order   = 'd.recorded_at ASC, d.id ASC';
    $params  = [':from' => $from . ' 00:00:00', ':to' => $to . ' 23:59:59'];
}
if ($roomId > 0) {
    $fromSql .= ' AND d.room_id = :rid';
    $params[':rid'] = $roomId;
}

// Ringkasan dihitung dari seluruh data pada periode
$aggStmt = $pdo->prepare(
    "SELECT COUNT(*) AS n, MIN(d.temperature) AS tmin, AVG(d.temperature) AS tavg, MAX(d.temperature) AS tmax,
            MIN(d.humidity) AS hmin, AVG(d.humidity) AS havg, MAX(d.humidity) AS hmax {$fromSql}"
);
$aggStmt->execute($params);
$agg = $aggStmt->fetch();
$total = (int) $agg['n'];

// Batas yang dipakai adalah batas saat pencatatan. Data lama yang belum menyimpannya memakai batas saat ini (ditandai *).
$stmt = $pdo->prepare(
    "SELECT {$columns}, r.name AS room_name, d.temperature, d.humidity, d.temp_min IS NULL AS limits_missing,
            COALESCE(d.temp_min, r.temp_min) AS temp_min, COALESCE(d.temp_max, r.temp_max) AS temp_max,
            COALESCE(d.humi_min, r.humi_min) AS humi_min, COALESCE(d.humi_max, r.humi_max) AS humi_max
     {$fromSql} ORDER BY {$order} LIMIT " . REPORT_MAX_ROWS
);
$stmt->execute($params);
$rows = $stmt->fetchAll();
$limit = static fn($v): string => (string) round((float) $v, 1);
$hasMissingLimits = in_array(1, array_map('intval', array_column($rows, 'limits_missing')), true);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <title>Laporan Pemantauan Suhu &amp; Kelembaban (<?= htmlspecialchars($from) ?> s/d <?= htmlspecialchars($to) ?>)</title>
  <style>
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; color: #0f172a; margin: 0; padding: 24px; background: #fff; font-size: 12px; }
    .no-print { margin-bottom: 18px; display: flex; gap: 10px; }
    .btn { padding: 8px 16px; border: 1px solid #cbd5e1; border-radius: 6px; background: #0f766e; color: #fff; font-weight: 700; cursor: pointer; text-decoration: none; }
    .btn-sec { background: #fff; color: #0f172a; }
    .header { border-bottom: 2px solid #0f172a; padding-bottom: 12px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: flex-end; }
    .header h1 { margin: 0 0 4px; font-size: 18px; }
    .header p { margin: 0; color: #475569; }
    .meta { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; background: #f8fafc; border: 1px solid #e2e8f0; padding: 10px 12px; margin-bottom: 16px; border-radius: 6px; }
    .meta div span { display: block; font-size: 10px; color: #64748b; text-transform: uppercase; }
    .meta div strong { font-size: 13px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
    th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; }
    th { background: #f1f5f9; font-size: 11px; }
    .warn { color: #b91c1c; font-weight: 700; }
    .ok { color: #15803d; font-weight: 700; }
    .sign-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 30px; text-align: center; }
    .sign-space { height: 64px; }
    @media print {
      .no-print { display: none !important; }
      body { padding: 0; }
      @page { size: A4 portrait; margin: 14mm; }
    }
  </style>
</head>
<body>
  <div class="no-print">
    <button class="btn" onclick="window.print()">Cetak / Simpan sebagai PDF</button>
    <a class="btn btn-sec" href="index.php">Kembali ke Dashboard</a>
  </div>

  <div class="header">
    <div>
      <h1>LAPORAN PEMANTAUAN SUHU &amp; KELEMBABAN RUANGAN</h1>
      <p><?= htmlspecialchars($settings['institution_name'], ENT_QUOTES, 'UTF-8') ?> &mdash; <?= htmlspecialchars($settings['site_name'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <div style="text-align:right;">
      <div><strong>Jenis:</strong> <?= $mode === 'scheduled' ? 'Log Jadwal Tetap' : 'Log Berkala' ?></div>
      <div><strong>Dicetak:</strong> <?= date('d/m/Y H:i') ?> WIB</div>
    </div>
  </div>

  <div class="meta">
    <div><span>Ruangan</span><strong><?= htmlspecialchars($roomLabel, ENT_QUOTES, 'UTF-8') ?></strong></div>
    <div><span>Periode</span><strong><?= htmlspecialchars($from) ?> s/d <?= htmlspecialchars($to) ?></strong></div>
    <div><span>Suhu (Min / Rata / Maks)</span><strong><?= $total ? sprintf('%.1f / %.1f / %.1f °C', $agg['tmin'], $agg['tavg'], $agg['tmax']) : '-' ?></strong></div>
    <div><span>Kelembaban (Min / Rata / Maks)</span><strong><?= $total ? sprintf('%.1f / %.1f / %.1f %%', $agg['hmin'], $agg['havg'], $agg['hmax']) : '-' ?></strong></div>
  </div>

  <?php if ($total > count($rows)): ?>
    <p class="warn">Laporan ini hanya memuat <?= number_format(count($rows), 0, ',', '.') ?> dari <?= number_format($total, 0, ',', '.') ?> data. Persempit periode atau pilih satu ruangan agar lengkap.</p>
  <?php endif; ?>

  <table>
    <thead>
      <tr>
        <th style="width:36px;">No</th>
        <?php if ($mode === 'scheduled'): ?>
          <th>Tanggal</th>
          <th>Jadwal</th>
        <?php else: ?>
          <th>Waktu Pencatatan</th>
        <?php endif; ?>
        <th>Ruangan</th>
        <th>Suhu (°C)</th>
        <th>Kelembaban (%)</th>
        <th>Batas Standar</th>
        <th>Status</th>
      </tr>
    </thead>
    <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="<?= $mode === 'scheduled' ? 8 : 7 ?>" style="text-align:center;color:#64748b;">Tidak ada data pada periode yang dipilih.</td></tr>
      <?php else: ?>
        <?php foreach ($rows as $i => $r): ?>
          <?php
            $t = (float) $r['temperature'];
            $h = (float) $r['humidity'];
            $noLimits = (int) $r['limits_missing'] === 1;
            $tempWarn = $t < (float) $r['temp_min'] || $t > (float) $r['temp_max'];
            $humiWarn = $h < (float) $r['humi_min'] || $h > (float) $r['humi_max'];
            if ($mode === 'scheduled') {
                // Status resmi adalah status yang tersimpan saat pencatatan
                $isWarn = $r['status'] === 'WARNING';
                if ($noLimits) {
                    $tempWarn = $humiWarn = false;
                }
            } else {
                $isWarn = $tempWarn || $humiWarn;
            }
          ?>
          <tr>
            <td><?= $i + 1 ?></td>
            <?php if ($mode === 'scheduled'): ?>
              <td><?= htmlspecialchars($r['log_date']) ?></td>
              <td><?= htmlspecialchars($r['schedule_slot']) ?></td>
            <?php else: ?>
              <td><?= htmlspecialchars($r['recorded_at']) ?></td>
            <?php endif; ?>
            <td><?= htmlspecialchars($r['room_name']) ?></td>
            <td class="<?= $tempWarn ? 'warn' : '' ?>"><?= number_format($t, 1) ?></td>
            <td class="<?= $humiWarn ? 'warn' : '' ?>"><?= number_format($h, 1) ?></td>
            <td><?= $limit($r['temp_min']) ?>–<?= $limit($r['temp_max']) ?>°C / <?= $limit($r['humi_min']) ?>–<?= $limit($r['humi_max']) ?>%<?= $noLimits ? ' *' : '' ?></td>
            <td class="<?= $isWarn ? 'warn' : 'ok' ?>"><?= $isWarn ? 'DI LUAR BATAS' : 'NORMAL' ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
  <?php if ($hasMissingLimits): ?>
    <p>* Data lama: batas saat pencatatan tidak tersimpan, yang tampil adalah batas saat ini.</p>
  <?php endif; ?>

  <div class="sign-grid">
    <div>
      <div>Petugas Pencatat / Operator</div>
      <div class="sign-space"></div>
      <div>( __________________________ )</div>
    </div>
    <div>
      <div>Mengetahui, Penanggung Jawab Unit</div>
      <div class="sign-space"></div>
      <div>( __________________________ )</div>
    </div>
  </div>
</body>
</html>
