<?php
/**
 * Endpoint GET data dashboard realtime semua ruangan, ringkasan KPI, dan alert aktif.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

require_once __DIR__ . '/../config/alerts.php';

requireLoginApi();

try {
    $pdo = getDb();
    $settings = getAppSettings($pdo);
    $timeoutSec = max(15, (int) ($settings['offline_timeout_sec'] ?? 120));

    syncOfflineAlerts($pdo, $timeoutSec);

    $roomsRaw = $pdo->query('SELECT * FROM rooms WHERE is_active = 1 ORDER BY id ASC')->fetchAll();

    $rooms = [];
    $onlineCount = 0;
    $offlineCount = 0;
    $alertRoomCount = 0;
    $temps = [];
    $humis = [];

    foreach ($roomsRaw as $r) {
        $eval = evaluateRoomStatus($r, $timeoutSec);
        if ($eval['is_online']) {
            $onlineCount++;
            if ($eval['sensor_ok'] && $r['last_temp'] !== null) {
                $temps[] = (float) $r['last_temp'];
            }
            if ($eval['sensor_ok'] && $r['last_humi'] !== null) {
                $humis[] = (float) $r['last_humi'];
            }
        } else {
            $offlineCount++;
        }

        if (in_array($eval['overall'], ['ALERT', 'SENSOR_ERROR'], true)) {
            $alertRoomCount++;
        }

        $rooms[] = [
            'id'               => (int) $r['id'],
            'code'             => $r['code'],
            'name'             => $r['name'],
            'description'      => $r['description'],
            'device_variant'   => $r['device_variant'],
            'sensor_type'      => $r['sensor_type'],
            'temp_min'         => (float) $r['temp_min'],
            'temp_max'         => (float) $r['temp_max'],
            'humi_min'         => (float) $r['humi_min'],
            'humi_max'         => (float) $r['humi_max'],
            'last_temp'        => $r['last_temp'] !== null ? (float) $r['last_temp'] : null,
            'last_humi'        => $r['last_humi'] !== null ? (float) $r['last_humi'] : null,
            'offset_temp'      => (float) $r['offset_temp'],
            'offset_humi'      => (float) $r['offset_humi'],
            'last_rssi'        => $r['last_rssi'] !== null ? (int) $r['last_rssi'] : null,
            'last_ip'          => $r['last_ip'],
            'firmware_version' => $r['firmware_version'],
            'last_seen_at'     => $r['last_seen_at'],
            'is_simulated'     => (bool) $r['is_simulated'],
            'status'           => $eval,
        ];
    }

    $activeAlerts = $pdo->query(
        'SELECT a.*, r.name AS room_name, r.code AS room_code
         FROM alerts a
         JOIN rooms r ON r.id = a.room_id
         WHERE a.is_acknowledged = 0 AND a.resolved_at IS NULL
         ORDER BY a.created_at DESC
         LIMIT 20'
    )->fetchAll();

    jsonResponse([
        'ok'          => true,
        'server_time' => date('Y-m-d H:i:s'),
        'settings'    => [
            'site_name'           => $settings['site_name'],
            'institution_name'    => $settings['institution_name'],
            'offline_timeout_sec' => $timeoutSec,
            'log_interval_min'    => (int) $settings['log_interval_min'],
            'schedule_times'      => $settings['schedule_times'],
        ],
        'summary'     => [
            'total_rooms'   => count($rooms),
            'online_rooms'  => $onlineCount,
            'offline_rooms' => $offlineCount,
            'alert_rooms'   => $alertRoomCount,
            'active_alerts' => count($activeAlerts),
            'avg_temp'      => count($temps) > 0 ? round(array_sum($temps) / count($temps), 1) : null,
            'avg_humi'      => count($humis) > 0 ? round(array_sum($humis) / count($humis), 1) : null,
        ],
        'rooms'         => $rooms,
        'active_alerts' => $activeAlerts,
    ]);
} catch (Throwable $e) {
    jsonResponse([
        'ok'    => false,
        'error' => 'Gagal memuat data dashboard: ' . $e->getMessage(),
        'needs_install' => str_contains(strtolower($e->getMessage()), 'unknown database') || str_contains(strtolower($e->getMessage()), "doesn't exist") || str_contains(strtolower($e->getMessage()), 'unknown column'),
    ], 500);
}
