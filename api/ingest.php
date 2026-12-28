<?php
/**
 * Endpoint Ingest Data dari ESP32 (Varian Layar Sentuh & Standalone).
 * Mendukung POST JSON (utama) dan GET query string (kompatibilitas/uji cepat).
 *
 * Contoh payload POST JSON:
 * {
 *   "api_key": "thermo-key-2026",
 *   "room_code": "ruang_utama",
 *   "room_name": "Ruang Utama",
 *   "temperature": 23.4,
 *   "humidity": 54.2,
 *   "temp_raw": 23.9,
 *   "humi_raw": 54.2,
 *   "offset_temp": -0.5,
 *   "offset_humi": 0.0,
 *   "variant": "esp32_touch",
 *   "sensor": "DHT22",
 *   "rssi": -61,
 *   "firmware": "2.3.0"
 * }
 *
 * Bentuk lain (api_key, room_code, dst. tetap sama):
 *   "sensor_error": true   tanpa temperature/humidity: perangkat hidup tetapi sensor gagal dibaca
 *   "backlog": [{"age_sec": 600, "temperature": 23.1, "humidity": 51, "temp_raw": .., "humi_raw": ..}]
 *                          data yang tertahan selama server/WiFi mati
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/alerts.php';

try {
    $pdo = getDb();
    $settings = getAppSettings($pdo);

    // Baca input dari JSON body atau fallback ke POST form / GET query
    $rawBody = file_get_contents('php://input') ?: '';
    $input = json_decode($rawBody, true);
    if (!is_array($input)) {
        $input = array_merge($_GET, $_POST);
    }

    // Validasi API Key (jika dikonfigurasi tidak kosong)
    $expectedKey = trim((string) ($settings['device_api_key'] ?? ''));
    $providedKey = trim((string) (
        $_SERVER['HTTP_X_API_KEY']
        ?? $input['api_key']
        ?? $input['key']
        ?? ''
    ));

    if ($expectedKey !== '' && !hash_equals($expectedKey, $providedKey)) {
        jsonResponse([
            'ok'    => false,
            'error' => 'API Key tidak valid atau belum diisi.',
        ], 401);
    }

    // Ambil parameter (mendukung nama field bahasa Inggris & Indonesia)
    $roomCodeRaw = (string) ($input['room_code'] ?? $input['ruang'] ?? '');
    $roomCode = sanitizeRoomCode($roomCodeRaw);
    $tempVal = $input['temperature'] ?? $input['suhu'] ?? null;
    $humiVal = $input['humidity'] ?? $input['lembab'] ?? null;

    $sensorError = ($input['sensor_error'] ?? false) === true;

    if (isset($input['backlog']) && is_array($input['backlog'])) {
        jsonResponse(storeBacklog($pdo, $settings, $roomCode, $input['backlog']));
    }

    if ($roomCode !== '' && $sensorError) {
        jsonResponse(recordSensorError($pdo, $roomCode, $input));
    }

    if ($roomCode === '' || $tempVal === null || $humiVal === null || !is_numeric($tempVal) || !is_numeric($humiVal)) {
        jsonResponse([
            'ok'    => false,
            'error' => 'Parameter wajib tidak lengkap: room_code/ruang, temperature/suhu, humidity/lembab.',
        ], 400);
    }

    $temperature = round((float) $tempVal, 2);
    $humidity    = round((float) $humiVal, 2);

    // Validasi rentang pembacaan masuk akal
    if ($temperature < -40 || $temperature > 125 || $humidity < -20 || $humidity > 120) {
        jsonResponse([
            'ok'    => false,
            'error' => 'Nilai suhu atau kelembaban di luar rentang sensor yang valid.',
        ], 422);
    }

    // Offset kalibrasi bisa mendorong nilai sedikit melewati 0–100%
    $humidity = max(0.0, min(100.0, $humidity));

    $tempRaw    = isset($input['temp_raw']) && is_numeric($input['temp_raw']) ? round((float) $input['temp_raw'], 2) : $temperature;
    $humiRaw    = isset($input['humi_raw']) && is_numeric($input['humi_raw']) ? round((float) $input['humi_raw'], 2) : $humidity;
    $offsetTemp = isset($input['offset_temp']) && is_numeric($input['offset_temp']) ? round((float) $input['offset_temp'], 2) : 0.0;
    $offsetHumi = isset($input['offset_humi']) && is_numeric($input['offset_humi']) ? round((float) $input['offset_humi'], 2) : 0.0;
    $rssi       = isset($input['rssi']) && is_numeric($input['rssi']) ? (int) $input['rssi'] : null;
    $firmware   = isset($input['firmware']) ? substr(trim((string) $input['firmware']), 0, 32) : null;
    $clientIp   = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

    $variantIn = (string) ($input['variant'] ?? '');
    $variant = in_array($variantIn, ['esp32_touch', 'esp32_standalone', 'other'], true) ? $variantIn : null;

    $sensorIn = strtoupper((string) ($input['sensor'] ?? ''));
    $sensor = in_array($sensorIn, ['DHT22', 'SHT31', 'OTHER'], true) ? $sensorIn : null;

    $nowStr = date('Y-m-d H:i:s');

    // Cari ruangan; jika belum ada, auto-register agar plug-and-play
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $roomCode]);
    $room = $stmt->fetch();

    if (!$room) {
        $autoName = trim((string) ($input['room_name'] ?? ''));
        if ($autoName === '') {
            $autoName = ucwords(str_replace(['_', '-'], ' ', $roomCode));
        }
        $insRoom = $pdo->prepare(
            'INSERT INTO rooms (code, name, description, device_variant, sensor_type, last_temp, last_humi, last_temp_raw, last_humi_raw, offset_temp, offset_humi, last_rssi, last_ip, firmware_version, last_seen_at)
             VALUES (:code, :name, :desc, :variant, :sensor, :t, :h, :tr, :hr, :ot, :oh, :rssi, :ip, :fw, :seen)'
        );
        $insRoom->execute([
            ':code'    => $roomCode,
            ':name'    => substr($autoName, 0, 100),
            ':desc'    => 'Terdaftar otomatis dari perangkat ESP32',
            ':variant' => $variant ?? 'esp32_standalone',
            ':sensor'  => $sensor ?? 'DHT22',
            ':t'       => $temperature,
            ':h'       => $humidity,
            ':tr'      => $tempRaw,
            ':hr'      => $humiRaw,
            ':ot'      => $offsetTemp,
            ':oh'      => $offsetHumi,
            ':rssi'    => $rssi,
            ':ip'      => $clientIp,
            ':fw'      => $firmware,
            ':seen'    => $nowStr,
        ]);
        $stmt->execute([':code' => $roomCode]);
        $room = $stmt->fetch();
    } else {
        $updRoom = $pdo->prepare(
            'UPDATE rooms
             SET last_temp = :t,
                 last_humi = :h,
                 last_temp_raw = :tr,
                 last_humi_raw = :hr,
                 offset_temp = :ot,
                 offset_humi = :oh,
                 last_rssi = COALESCE(:rssi, last_rssi),
                 last_ip = :ip,
                 firmware_version = COALESCE(:fw, firmware_version),
                 device_variant = COALESCE(:variant, device_variant),
                 sensor_type = COALESCE(:sensor, sensor_type),
                 last_seen_at = :seen,
                 is_simulated = 0,
                 sensor_ok = 1
             WHERE id = :id'
        );
        $updRoom->execute([
            ':t'       => $temperature,
            ':h'       => $humidity,
            ':tr'      => $tempRaw,
            ':hr'      => $humiRaw,
            ':ot'      => $offsetTemp,
            ':oh'      => $offsetHumi,
            ':rssi'    => $rssi,
            ':ip'      => $clientIp,
            ':fw'      => $firmware,
            ':variant' => $variant,
            ':sensor'  => $sensor,
            ':seen'    => $nowStr,
            ':id'      => $room['id'],
        ]);

        // Perangkat asli mulai mengirim: tutup alert yang berasal dari simulasi
        if ((int) $room['is_simulated'] === 1) {
            $pdo->prepare("UPDATE alerts SET is_acknowledged = 1, acknowledged_at = NOW(), resolved_at = NOW(), open_key = NULL
                           WHERE room_id = :rid AND resolved_at IS NULL AND message LIKE '[SIMULASI]%'")
                ->execute([':rid' => $room['id']]);
        }
    }

    $roomId = (int) $room['id'];
    $tempMin = (float) $room['temp_min'];
    $tempMax = (float) $room['temp_max'];
    $humiMin = (float) $room['humi_min'];
    $humiMax = (float) $room['humi_max'];

    closeAlert($pdo, $roomId, 'CONNECTION', 'OFFLINE');
    closeAlert($pdo, $roomId, 'SENSOR', 'ERROR');

    // 1. Simpan ke readings tiap interval log, dan segera bila status berubah atau lonjakan memburuk
    $intervalMin = max(1, (int) ($settings['log_interval_min'] ?? 5));
    $lastLogStmt = $pdo->prepare(
        'SELECT temperature, humidity, recorded_at FROM readings WHERE room_id = :rid AND is_simulated = 0 ORDER BY recorded_at DESC, id DESC LIMIT 1'
    );
    $lastLogStmt->execute([':rid' => $roomId]);
    $lastLog = $lastLogStmt->fetch();

    $loggedReading = false;
    if (!$lastLog
        || (time() - strtotime((string) $lastLog['recorded_at'])) >= ($intervalMin * 60)
        || isNotableChange((float) $lastLog['temperature'], $temperature, $tempMin, $tempMax, 0.5)
        || isNotableChange((float) $lastLog['humidity'], $humidity, $humiMin, $humiMax, 2.0)) {
        $insReading = $pdo->prepare(
            'INSERT INTO readings (room_id, temperature, humidity, temp_raw, humi_raw, temp_min, temp_max, humi_min, humi_max, rssi, recorded_at)
             VALUES (:rid, :t, :h, :tr, :hr, :tmin, :tmax, :hmin, :hmax, :rssi, :rec)'
        );
        $insReading->execute([
            ':rid'  => $roomId,
            ':t'    => $temperature,
            ':h'    => $humidity,
            ':tr'   => $tempRaw,
            ':hr'   => $humiRaw,
            ':tmin' => $tempMin,
            ':tmax' => $tempMax,
            ':hmin' => $humiMin,
            ':hmax' => $humiMax,
            ':rssi' => $rssi,
            ':rec'  => $nowStr,
        ]);
        $loggedReading = true;
    }

    // 2. Pencatatan otomatis jadwal tetap harian (mis. 08:00 & 14:00 dalam jendela toleransi menit)
    $scheduleLogged = null;
    $scheduleTimesRaw = (string) ($settings['schedule_times'] ?? '08:00,14:00');
    $windowMin = max(1, min(59, (int) ($settings['schedule_window_min'] ?? 15)));
    $today = date('Y-m-d');
    $nowTs = time();

    foreach (array_filter(array_map('trim', explode(',', $scheduleTimesRaw))) as $slot) {
        if (!preg_match('/^\d{2}:\d{2}$/', $slot)) {
            continue;
        }
        $slotTs = strtotime("{$today} {$slot}:00");
        if ($slotTs !== false && $nowTs >= $slotTs && ($nowTs - $slotTs) <= ($windowMin * 60)) {
            $statusSlot = ($temperature < $tempMin || $temperature > $tempMax || $humidity < $humiMin || $humidity > $humiMax)
                ? 'WARNING'
                : 'NORMAL';
            $insSched = $pdo->prepare(
                'INSERT IGNORE INTO scheduled_logs (room_id, log_date, schedule_slot, temperature, humidity, status, temp_min, temp_max, humi_min, humi_max, recorded_at)
                 VALUES (:rid, :ldate, :slot, :t, :h, :st, :tmin, :tmax, :hmin, :hmax, :rec)'
            );
            $insSched->execute([
                ':rid'   => $roomId,
                ':ldate' => $today,
                ':slot'  => $slot,
                ':t'     => $temperature,
                ':h'     => $humidity,
                ':st'    => $statusSlot,
                ':tmin'  => $tempMin,
                ':tmax'  => $tempMax,
                ':hmin'  => $humiMin,
                ':hmax'  => $humiMax,
                ':rec'   => $nowStr,
            ]);
            if ($insSched->rowCount() > 0) {
                $scheduleLogged = $slot;
            }
        }
    }

    // 3. Alert ambang batas ruangan ini, dan alert offline untuk ruangan lain
    $alertsNew = syncThresholdAlerts($pdo, $room, $temperature, $humidity);
    syncOfflineAlerts($pdo, max(15, (int) ($settings['offline_timeout_sec'] ?? 120)));

    jsonResponse([
        'ok'              => true,
        'server_time'     => $nowStr,
        'room_code'       => $roomCode,
        'room_name'       => $room['name'],
        'logged_reading'  => $loggedReading,
        'schedule_logged' => $scheduleLogged,
        'alerts_new'      => $alertsNew,
        'thresholds'      => [
            'temp_min' => $tempMin,
            'temp_max' => $tempMax,
            'humi_min' => $humiMin,
            'humi_max' => $humiMax,
        ],
    ]);
} catch (Throwable $e) {
    jsonResponse([
        'ok'    => false,
        'error' => 'Kesalahan server: ' . $e->getMessage(),
    ], 500);
}

/**
 * True bila nilai berpindah status (normal/tinggi/rendah), atau makin jauh di luar batas sebesar $step.
 */
function isNotableChange(float $previous, float $current, float $min, float $max, float $step): bool
{
    $state = static fn(float $v): int => $v > $max ? 1 : ($v < $min ? -1 : 0);
    if ($state($previous) !== $state($current)) {
        return true;
    }
    return match ($state($current)) {
        1       => $current >= $previous + $step,
        -1      => $current <= $previous - $step,
        default => false,
    };
}

function findRoom(PDO $pdo, string $roomCode): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $roomCode]);
    return $stmt->fetch() ?: null;
}

/**
 * Perangkat hidup tetapi sensornya gagal dibaca: catat kehadiran dan buka alert, tanpa menyimpan angka.
 */
function recordSensorError(PDO $pdo, string $roomCode, array $input): array
{
    $room = findRoom($pdo, $roomCode);
    if (!$room) {
        return ['ok' => true, 'message' => 'Ruangan terdaftar setelah sensor mengirim pembacaan pertama.'];
    }
    $roomId = (int) $room['id'];
    $pdo->prepare(
        'UPDATE rooms SET sensor_ok = 0, is_simulated = 0, last_seen_at = :seen, last_ip = :ip, last_rssi = COALESCE(:rssi, last_rssi) WHERE id = :id'
    )->execute([
        ':seen' => date('Y-m-d H:i:s'),
        ':ip'   => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ':rssi' => isset($input['rssi']) && is_numeric($input['rssi']) ? (int) $input['rssi'] : null,
        ':id'   => $roomId,
    ]);
    closeAlert($pdo, $roomId, 'CONNECTION', 'OFFLINE');
    $isNew = openAlert($pdo, $roomId, 'SENSOR', 'ERROR', "Sensor {$room['name']} gagal dibaca. Periksa kabel atau ganti sensor.");
    return ['ok' => true, 'room_code' => $roomCode, 'alerts_new' => (int) $isNew];
}

/**
 * Menyimpan data yang tertahan di perangkat selama server/WiFi mati.
 * Umur data dihitung perangkat, jadi tidak bergantung pada NTP. Aman bila batch yang sama terkirim dua kali.
 */
function storeBacklog(PDO $pdo, array $settings, string $roomCode, array $items): array
{
    $room = findRoom($pdo, $roomCode);
    if (!$room) {
        jsonResponse(['ok' => false, 'error' => 'Ruangan belum terdaftar.'], 404);
    }
    $roomId = (int) $room['id'];
    $limits = [
        ':tmin' => $room['temp_min'], ':tmax' => $room['temp_max'],
        ':hmin' => $room['humi_min'], ':hmax' => $room['humi_max'],
    ];
    $near = $pdo->prepare('SELECT 1 FROM readings WHERE room_id = :rid AND recorded_at BETWEEN :a AND :b LIMIT 1');
    $insReading = $pdo->prepare(
        'INSERT INTO readings (room_id, temperature, humidity, temp_raw, humi_raw, temp_min, temp_max, humi_min, humi_max, recorded_at)
         VALUES (:rid, :t, :h, :tr, :hr, :tmin, :tmax, :hmin, :hmax, :rec)'
    );
    $insSched = $pdo->prepare(
        'INSERT IGNORE INTO scheduled_logs (room_id, log_date, schedule_slot, temperature, humidity, status, temp_min, temp_max, humi_min, humi_max, recorded_at)
         VALUES (:rid, :ldate, :slot, :t, :h, :st, :tmin, :tmax, :hmin, :hmax, :rec)'
    );
    $windowSec = max(1, min(59, (int) $settings['schedule_window_min'])) * 60;
    $stored = 0;

    foreach (array_slice($items, 0, 50) as $item) {
        if (!is_array($item)
            || !is_numeric($item['age_sec'] ?? null) || !is_numeric($item['temperature'] ?? null) || !is_numeric($item['humidity'] ?? null)
            || $item['age_sec'] < 0 || $item['age_sec'] > 7 * 86400
            || $item['temperature'] < -40 || $item['temperature'] > 125) {
            continue;
        }
        $ts = time() - (int) $item['age_sec'];
        $t = round((float) $item['temperature'], 2);
        $h = round(max(0.0, min(100.0, (float) $item['humidity'])), 2);

        $near->execute([':rid' => $roomId, ':a' => date('Y-m-d H:i:s', $ts - 60), ':b' => date('Y-m-d H:i:s', $ts + 60)]);
        if (!$near->fetchColumn()) {
            $insReading->execute([
                ':rid' => $roomId, ':t' => $t, ':h' => $h,
                ':tr'  => is_numeric($item['temp_raw'] ?? null) ? round((float) $item['temp_raw'], 2) : $t,
                ':hr'  => is_numeric($item['humi_raw'] ?? null) ? round((float) $item['humi_raw'], 2) : $h,
                ':rec' => date('Y-m-d H:i:s', $ts),
            ] + $limits);
            $stored++;
        }

        $warning = $t < (float) $room['temp_min'] || $t > (float) $room['temp_max'] || $h < (float) $room['humi_min'] || $h > (float) $room['humi_max'];
        foreach (array_map('trim', explode(',', (string) $settings['schedule_times'])) as $slot) {
            $slotTs = preg_match('/^\d{2}:\d{2}$/', $slot) ? strtotime(date('Y-m-d', $ts) . " {$slot}:00") : false;
            if ($slotTs !== false && $ts >= $slotTs && $ts - $slotTs <= $windowSec) {
                $insSched->execute([
                    ':rid' => $roomId, ':ldate' => date('Y-m-d', $ts), ':slot' => $slot, ':t' => $t, ':h' => $h,
                    ':st'  => $warning ? 'WARNING' : 'NORMAL', ':rec' => date('Y-m-d H:i:s', $ts),
                ] + $limits);
            }
        }
    }
    return ['ok' => true, 'backlog_stored' => $stored];
}
