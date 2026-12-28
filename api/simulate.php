<?php
/**
 * Endpoint simulasi pengiriman data sensor untuk uji coba Web Dashboard
 * sebelum perangkat keras ESP32 dinyalakan.
 *
 * Hanya menyentuh ruangan yang belum pernah menerima data perangkat asli. Datanya ditandai
 * is_simulated, tidak masuk laporan, dan tidak pernah mengisi scheduled_logs.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

require_once __DIR__ . '/../config/alerts.php';

requireLoginApi();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Metode tidak didukung.'], 405);
}

try {
    $pdo = getDb();
    $rooms = $pdo->query('SELECT * FROM rooms WHERE is_active = 1 AND (last_seen_at IS NULL OR is_simulated = 1)')->fetchAll();
    if (!$rooms) {
        jsonResponse(['ok' => false, 'error' => 'Tidak ada ruangan untuk simulasi: semua ruangan aktif sudah memakai data perangkat asli.'], 400);
    }

    $nowStr = date('Y-m-d H:i:s');
    $updated = 0;

    foreach ($rooms as $r) {
        $tMid = ((float) $r['temp_min'] + (float) $r['temp_max']) / 2;
        $hMid = ((float) $r['humi_min'] + (float) $r['humi_max']) / 2;

        // Sesekali buat data sedikit keluar ambang batas pada 1 ruangan agar alert bisa diuji
        $temp = round($tMid + (mt_rand(-35, 45) / 10), 1);
        $humi = round($hMid + (mt_rand(-100, 110) / 10), 1);
        $rssi = mt_rand(-74, -48);

        $upd = $pdo->prepare(
            'UPDATE rooms SET last_temp = :t, last_humi = :h, last_temp_raw = :tr, last_humi_raw = :hr,
                              last_rssi = :rssi, last_ip = :ip, firmware_version = :fw, last_seen_at = :seen, is_simulated = 1
             WHERE id = :id'
        );
        $upd->execute([
            ':t'    => $temp,
            ':h'    => $humi,
            ':tr'   => $temp,
            ':hr'   => $humi,
            ':rssi' => $rssi,
            ':ip'   => '192.168.1.' . (100 + (int) $r['id']),
            ':fw'   => '2.2.0-sim',
            ':seen' => $nowStr,
            ':id'   => $r['id'],
        ]);

        // Simpan 1 titik ke tabel readings untuk grafik
        $insR = $pdo->prepare(
            'INSERT INTO readings (room_id, temperature, humidity, temp_raw, humi_raw, temp_min, temp_max, humi_min, humi_max, rssi, recorded_at, is_simulated)
             VALUES (:rid, :t, :h, :tr, :hr, :tmin, :tmax, :hmin, :hmax, :rssi, :rec, 1)'
        );
        $insR->execute([
            ':rid'  => $r['id'],
            ':t'    => $temp,
            ':h'    => $humi,
            ':tr'   => $temp,
            ':hr'   => $humi,
            ':tmin' => $r['temp_min'],
            ':tmax' => $r['temp_max'],
            ':hmin' => $r['humi_min'],
            ':hmax' => $r['humi_max'],
            ':rssi' => $rssi,
            ':rec'  => $nowStr,
        ]);

        syncThresholdAlerts($pdo, $r, $temp, $humi, '[SIMULASI] ');

        $updated++;
    }

    jsonResponse(['ok' => true, 'message' => "Simulasi data berhasil dikirim untuk {$updated} ruangan."]);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
