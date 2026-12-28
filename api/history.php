<?php
/**
 * Endpoint GET riwayat pembacaan (berkala atau jadwal tetap) untuk grafik & tabel.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

requireLoginApi();

const HISTORY_MAX_ROWS = 10000;

try {
    $pdo = getDb();

    $roomId = isset($_GET['room_id']) && is_numeric($_GET['room_id']) ? (int) $_GET['room_id'] : 0;
    $mode   = ($_GET['mode'] ?? 'readings') === 'scheduled' ? 'scheduled' : 'readings';
    $from   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-1 day'));
    $to     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');

    if ($mode === 'scheduled') {
        $fromSql = 'FROM scheduled_logs d JOIN rooms r ON r.id = d.room_id WHERE d.log_date BETWEEN :from AND :to';
        $columns = 'd.id, d.room_id, r.name AS room_name, r.code AS room_code, d.log_date, d.schedule_slot,
                    d.temperature, d.humidity, d.status, d.recorded_at';
        $order   = 'd.log_date DESC, d.schedule_slot DESC, r.name ASC';
        $params  = [':from' => $from, ':to' => $to];
    } else {
        $fromSql = 'FROM readings d JOIN rooms r ON r.id = d.room_id WHERE d.recorded_at BETWEEN :from AND :to';
        $columns = 'd.id, d.room_id, r.name AS room_name, r.code AS room_code,
                    d.temperature, d.humidity, d.rssi, d.recorded_at, d.is_simulated';
        $order   = 'd.recorded_at DESC, d.id DESC';
        $params  = [':from' => $from . ' 00:00:00', ':to' => $to . ' 23:59:59'];
    }
    if ($roomId > 0) {
        $fromSql .= ' AND d.room_id = :rid';
        $params[':rid'] = $roomId;
    }

    // Statistik dihitung dari seluruh data pada rentang, bukan hanya baris yang ditampilkan
    $statStmt = $pdo->prepare(
        "SELECT COUNT(*) AS n, MIN(d.temperature) AS tmin, MAX(d.temperature) AS tmax, AVG(d.temperature) AS tavg,
                MIN(d.humidity) AS hmin, MAX(d.humidity) AS hmax, AVG(d.humidity) AS havg {$fromSql}"
    );
    $statStmt->execute($params);
    $agg = $statStmt->fetch();
    $total = (int) $agg['n'];
    $num = static fn($v): ?float => $v === null ? null : round((float) $v, 1);
    $stats = [
        'count'    => $total,
        'temp_min' => $num($agg['tmin']),
        'temp_max' => $num($agg['tmax']),
        'temp_avg' => $num($agg['tavg']),
        'humi_min' => $num($agg['hmin']),
        'humi_max' => $num($agg['hmax']),
        'humi_avg' => $num($agg['havg']),
    ];

    // Bila melebihi batas, yang diambil adalah data TERBARU
    $stmt = $pdo->prepare("SELECT {$columns} {$fromSql} ORDER BY {$order} LIMIT " . HISTORY_MAX_ROWS);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($mode === 'readings') {
        $rows = array_reverse($rows); // grafik membutuhkan urutan waktu menaik
    }

    jsonResponse([
        'ok'    => true,
        'mode'  => $mode,
        'from'  => $from,
        'to'    => $to,
        'stats' => $stats,
        'truncated' => $total > count($rows),
        'rows'  => $rows,
    ]);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
