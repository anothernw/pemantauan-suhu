<?php
/**
 * Endpoint simulasi pengiriman data sensor untuk uji coba Web Dashboard
 * sebelum perangkat keras ESP32 dinyalakan.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

try {
    $pdo = getDb();
    $rooms = $pdo->query('SELECT * FROM rooms WHERE is_active = 1')->fetchAll();
    if (!$rooms) {
        jsonResponse(['ok' => false, 'error' => 'Belum ada ruangan aktif.'], 400);
    }

    $nowStr = date('Y-m-d H:i:s');
    $today  = date('Y-m-d');
    $updated = 0;

    foreach ($rooms as $r) {
        $tMid = ((float) $r['temp_min'] + (float) $r['temp_max']) / 2;
        $hMid = ((float) $r['humi_min'] + (float) $r['humi_max']) / 2;

        // Sesekali buat data sedikit keluar ambang batas pada 1 ruangan agar alert bisa diuji
        $temp = round($tMid + (mt_rand(-35, 45) / 10), 1);
        $humi = round($hMid + (mt_rand(-100, 110) / 10), 1);
        $rssi = mt_rand(-74, -48);

        $upd = $pdo->prepare(
            'UPDATE rooms SET last_temp = :t, last_humi = :h, last_temp_raw = :t, last_humi_raw = :h,
                              last_rssi = :rssi, last_ip = :ip, firmware_version = :fw, last_seen_at = :seen
             WHERE id = :id'
        );
        $upd->execute([
            ':t'    => $temp,
            ':h'    => $humi,
            ':rssi' => $rssi,
            ':ip'   => '192.168.1.' . (100 + (int) $r['id']),
            ':fw'   => '2.2.0-sim',
            ':seen' => $nowStr,
            ':id'   => $r['id'],
        ]);

        // Simpan 1 titik ke tabel readings untuk grafik
        $insR = $pdo->prepare(
            'INSERT INTO readings (room_id, temperature, humidity, temp_raw, humi_raw, rssi, recorded_at)
             VALUES (:rid, :t, :h, :t, :h, :rssi, :rec)'
        );
        $insR->execute([
            ':rid'  => $r['id'],
            ':t'    => $temp,
            ':h'    => $humi,
            ':rssi' => $rssi,
            ':rec'  => $nowStr,
        ]);

        // Simpan juga ke jadwal simulasi (08:00) jika belum ada hari ini agar tab Laporan Jadwal langsung bisa diuji
        $statusSlot = ($temp < (float) $r['temp_min'] || $temp > (float) $r['temp_max'] || $humi < (float) $r['humi_min'] || $humi > (float) $r['humi_max'])
            ? 'WARNING' : 'NORMAL';
        $insS = $pdo->prepare(
            'INSERT IGNORE INTO scheduled_logs (room_id, log_date, schedule_slot, temperature, humidity, status, recorded_at)
             VALUES (:rid, :ld, :slot, :t, :h, :st, :rec)'
        );
        $insS->execute([
            ':rid'  => $r['id'],
            ':ld'   => $today,
            ':slot' => '08:00',
            ':t'    => $temp,
            ':h'    => $humi,
            ':st'   => $statusSlot,
            ':rec'  => $nowStr,
        ]);

        // Evaluasi alert
        if ($temp > (float) $r['temp_max']) {
            $pdo->prepare(
                'INSERT INTO alerts (room_id, metric, alert_type, measured_value, threshold_value, message, created_at)
                 SELECT :rid, "TEMPERATURE", "HIGH", :mv, :tv, :msg, :created
                 FROM DUAL WHERE NOT EXISTS (
                   SELECT 1 FROM alerts WHERE room_id = :rid2 AND metric = "TEMPERATURE" AND alert_type = "HIGH" AND is_acknowledged = 0
                 )'
            )->execute([
                ':rid'     => $r['id'],
                ':rid2'    => $r['id'],
                ':mv'      => $temp,
                ':tv'      => $r['temp_max'],
                ':msg'     => sprintf('Suhu %s terlalu tinggi (%.1f°C > batas %.1f°C)', $r['name'], $temp, (float) $r['temp_max']),
                ':created' => $nowStr,
            ]);
        }

        $updated++;
    }

    jsonResponse(['ok' => true, 'message' => "Simulasi data berhasil dikirim untuk {$updated} ruangan."]);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
