<?php
/**
 * Endpoint Ekspor Laporan CSV (UTF-8 BOM, langsung rapi saat dibuka di Microsoft Excel).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

requireLoginApi();

try {
    $pdo = getDb();

    $roomId = isset($_GET['room_id']) && is_numeric($_GET['room_id']) ? (int) $_GET['room_id'] : 0;
    $mode   = ($_GET['mode'] ?? 'readings') === 'scheduled' ? 'scheduled' : 'readings';
    $from   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-7 days'));
    $to     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');

    $filename = sprintf('laporan_suhu_%s_%s_sd_%s.csv', $mode, $from, $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM agar Excel membaca karakter °C dengan benar
    fwrite($out, "\xEF\xBB\xBF");

    if ($mode === 'scheduled') {
        fputcsv($out, ['Tanggal', 'Jadwal', 'Kode Ruangan', 'Nama Ruangan', 'Suhu (°C)', 'Kelembaban (%)', 'Status', 'Waktu Tercatat', 'Batas Suhu Min', 'Batas Suhu Maks', 'Batas Kelembaban Min', 'Batas Kelembaban Maks']);
        $sql = 'SELECT s.log_date, s.schedule_slot, r.code, r.name, s.temperature, s.humidity, s.status, s.recorded_at,
                       s.temp_min, s.temp_max, s.humi_min, s.humi_max
                FROM scheduled_logs s
                JOIN rooms r ON r.id = s.room_id
                WHERE s.log_date BETWEEN :from AND :to';
        $params = [':from' => $from, ':to' => $to];
        if ($roomId > 0) {
            $sql .= ' AND s.room_id = :rid';
            $params[':rid'] = $roomId;
        }
        $sql .= ' ORDER BY s.log_date ASC, s.schedule_slot ASC, r.name ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            fputcsv($out, $row);
        }
    } else {
        fputcsv($out, ['Waktu', 'Kode Ruangan', 'Nama Ruangan', 'Suhu (°C)', 'Kelembaban (%)', 'Sinyal WiFi (dBm)', 'Batas Suhu Min', 'Batas Suhu Maks', 'Batas Kelembaban Min', 'Batas Kelembaban Maks']);
        $sql = 'SELECT d.recorded_at, r.code, r.name, d.temperature, d.humidity, d.rssi,
                       d.temp_min, d.temp_max, d.humi_min, d.humi_max
                FROM readings d
                JOIN rooms r ON r.id = d.room_id
                WHERE d.is_simulated = 0 AND d.recorded_at BETWEEN :from AND :to';
        $params = [':from' => $from . ' 00:00:00', ':to' => $to . ' 23:59:59'];
        if ($roomId > 0) {
            $sql .= ' AND d.room_id = :rid';
            $params[':rid'] = $roomId;
        }
        $sql .= ' ORDER BY d.recorded_at ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            fputcsv($out, $row);
        }
    }

    fclose($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Gagal mengekspor CSV: ' . $e->getMessage();
}
