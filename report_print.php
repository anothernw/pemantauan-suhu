<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';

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
    $sql = 'SELECT s.log_date, s.schedule_slot, r.name AS room_name, r.temp_min, r.temp_max, r.humi_min, r.humi_max,
                   s.temperature, s.humidity, s.status, s.recorded_at
            FROM scheduled_logs s
            JOIN rooms r ON r.id = s.room_id
            WHERE s.log_date BETWEEN :from AND :to';
    $params = [':from' => $from, ':to' => $to];
    if ($roomId > 0) {
        $sql .= ' AND s.room_id = :rid';
        $params[':rid'] = $roomId;
    }
    $sql .= ' ORDER BY s.log_date ASC, s.schedule_slot ASC, r.name ASC';
} else {
    $sql = 'SELECT d.recorded_at, r.name AS room_name, r.temp_min, r.temp_max, r.humi_min, r.humi_max,
                   d.temperature, d.humidity
            FROM readings d
            JOIN rooms r ON r.id = d.room_id
            WHERE d.recorded_at BETWEEN :from AND :to';
    $params = [':from' => $from . ' 00:00:00', ':to' => $to . ' 23:59:59'];
    if ($roomId > 0) {
        $sql .= ' AND d.room_id = :rid';
        $params[':rid'] = $roomId;
    }
    $sql .= ' ORDER BY d.recorded_at ASC LIMIT 2000';
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$temps = array_map(static fn($r) => (float) $r['temperature'], $rows);
$humis = array_map(static fn($r) => (float) $r['humidity'], $rows);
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
    <div><span>Suhu (Min / Rata / Maks)</span><strong><?= $temps ? sprintf('%.1f / %.1f / %.1f °C', min($temps), array_sum($temps)/count($temps), max($temps)) : '-' ?></strong></div>
    <div><span>Kelembaban (Min / Rata / Maks)</span><strong><?= $humis ? sprintf('%.1f / %.1f / %.1f %%', min($humis), array_sum($humis)/count($humis), max($humis)) : '-' ?></strong></div>
  </div>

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
            $isWarn = $t < (float) $r['temp_min'] || $t > (float) $r['temp_max'] || $h < (float) $r['humi_min'] || $h > (float) $r['humi_max'];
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
            <td class="<?= ($t < (float) $r['temp_min'] || $t > (float) $r['temp_max']) ? 'warn' : '' ?>"><?= number_format($t, 1) ?></td>
            <td class="<?= ($h < (float) $r['humi_min'] || $h > (float) $r['humi_max']) ? 'warn' : '' ?>"><?= number_format($h, 1) ?></td>
            <td><?= number_format((float) $r['temp_min'], 0) ?>–<?= number_format((float) $r['temp_max'], 0) ?>°C / <?= number_format((float) $r['humi_min'], 0) ?>–<?= number_format((float) $r['humi_max'], 0) ?>%</td>
            <td class="<?= $isWarn ? 'warn' : 'ok' ?>"><?= $isWarn ? 'DI LUAR BATAS' : 'NORMAL' ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>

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
