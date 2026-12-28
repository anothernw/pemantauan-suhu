<?php
/**
 * Endpoint GET & POST pengaturan sistem.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

requireLoginApi();

try {
    $pdo = getDb();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        jsonResponse(['ok' => true, 'settings' => getAppSettings($pdo)]);
    }

    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $allowed = [
            'site_name',
            'institution_name',
            'device_api_key',
            'offline_timeout_sec',
            'log_interval_min',
            'schedule_times',
            'schedule_window_min',
        ];

        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );

        if (array_key_exists('schedule_times', $body)) {
            $slots = [];
            foreach (array_filter(array_map('trim', explode(',', (string) $body['schedule_times'])), 'strlen') as $raw) {
                if (!preg_match('/^(\d{1,2})[:.](\d{2})$/', $raw, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
                    jsonResponse(['ok' => false, 'error' => "Jam jadwal \"{$raw}\" tidak valid. Gunakan format HH:MM, contoh 08:00,14:00."], 400);
                }
                $slots[] = sprintf('%02d:%s', (int) $m[1], $m[2]);
            }
            if (!$slots) {
                jsonResponse(['ok' => false, 'error' => 'Isi minimal satu jam jadwal, contoh 08:00.'], 400);
            }
            sort($slots);
            $body['schedule_times'] = implode(',', array_unique($slots));
        }

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $val = trim((string) $body[$key]);
            if ($key === 'offline_timeout_sec') {
                $val = (string) max(15, min(3600, (int) $val));
            } elseif ($key === 'log_interval_min') {
                $val = (string) max(1, min(1440, (int) $val));
            } elseif ($key === 'schedule_window_min') {
                $val = (string) max(1, min(59, (int) $val));
            }
            $stmt->execute([':k' => $key, ':v' => $val]);
        }

        jsonResponse([
            'ok'       => true,
            'message'  => 'Pengaturan berhasil disimpan.',
            'settings' => getAppSettings($pdo),
        ]);
    }

    jsonResponse(['ok' => false, 'error' => 'Metode tidak didukung.'], 405);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
