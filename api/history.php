<?php
/**
 * Endpoint GET riwayat pembacaan (berkala atau jadwal tetap) untuk grafik & tabel.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

try {
    $pdo = getDb();

    $roomId = isset($_GET['room_id']) && is_numeric($_GET['room_id']) ? (int) $_GET['room_id'] : 0;
    $mode   = ($_GET['mode'] ?? 'readings') === 'scheduled' ? 'scheduled' : 'readings';
    $from   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-1 day'));
    $to     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');

    if ($mode === 'scheduled') {
        $sql = 'SELECT s.id, s.room_id, r.name AS room_name, r.code AS room_code, s.log_date, s.schedule_slot,
                       s.temperature, s.humidity, s.status, s.recorded_at
                FROM scheduled_logs s
                JOIN rooms r ON r.id = s.room_id
                WHERE s.log_date BETWEEN :from AND :to';
        $params = [':from' => $from, ':to' => $to];
        if ($roomId > 0) {
            $sql .= ' AND s.room_id = :rid';
            $params[':rid'] = $roomId;
        }
        $sql .= ' ORDER BY s.log_date DESC, s.schedule_slot DESC, r.name ASC LIMIT 1000';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } else {
        $sql = 'SELECT d.id, d.room_id, r.name AS room_name, r.code AS room_code,
                       d.temperature, d.humidity, d.rssi, d.recorded_at
                FROM readings d
                JOIN rooms r ON r.id = d.room_id
                WHERE d.recorded_at BETWEEN :from AND :to';
        $params = [':from' => $from . ' 00:00:00', ':to' => $to . ' 23:59:59'];
        if ($roomId > 0) {
            $sql .= ' AND d.room_id = :rid';
            $params[':rid'] = $roomId;
        }
        $sql .= ' ORDER BY d.recorded_at ASC LIMIT 1500';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }

    // Hitung statistik ringkas
    $temps = array_map(static fn($r) => (float) $r['temperature'], $rows);
    $humis = array_map(static fn($r) => (float) $r['humidity'], $rows);

    $stats = [
        'count'    => count($rows),
        'temp_min' => count($temps) ? round(min($temps), 1) : null,
        'temp_max' => count($temps) ? round(max($temps), 1) : null,
        'temp_avg' => count($temps) ? round(array_sum($temps) / count($temps), 1) : null,
        'humi_min' => count($humis) ? round(min($humis), 1) : null,
        'humi_max' => count($humis) ? round(max($humis), 1) : null,
        'humi_avg' => count($humis) ? round(array_sum($humis) / count($humis), 1) : null,
    ];

    jsonResponse([
        'ok'    => true,
        'mode'  => $mode,
        'from'  => $from,
        'to'    => $to,
        'stats' => $stats,
        'rows'  => $rows,
    ]);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
