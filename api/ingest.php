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
 *   "firmware": "2.2.0"
 * }
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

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

    if ($roomCode === '' || $tempVal === null || $humiVal === null || !is_numeric($tempVal) || !is_numeric($humiVal)) {
        jsonResponse([
            'ok'    => false,
            'error' => 'Parameter wajib tidak lengkap: room_code/ruang, temperature/suhu, humidity/lembab.',
        ], 400);
    }

    $temperature = round((float) $tempVal, 2);
    $humidity    = round((float) $humiVal, 2);

    // Validasi rentang pembacaan masuk akal
    if ($temperature < -40 || $temperature > 125 || $humidity < 0 || $humidity > 100) {
        jsonResponse([
            'ok'    => false,
            'error' => 'Nilai suhu atau kelembaban di luar rentang sensor yang valid.',
        ], 422);
    }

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
                 last_seen_at = :seen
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
    }

    $roomId = (int) $room['id'];
    $tempMin = (float) $room['temp_min'];
    $tempMax = (float) $room['temp_max'];
    $humiMin = (float) $room['humi_min'];
    $humiMax = (float) $room['humi_max'];

    // 1. Simpan ke tabel readings sesuai interval log (default 5 menit) agar database tetap ringan
    $intervalMin = max(1, (int) ($settings['log_interval_min'] ?? 5));
    $lastLogStmt = $pdo->prepare('SELECT recorded_at FROM readings WHERE room_id = :rid ORDER BY id DESC LIMIT 1');
    $lastLogStmt->execute([':rid' => $roomId]);
    $lastLog = $lastLogStmt->fetchColumn();

    $loggedReading = false;
    if (!$lastLog || (time() - strtotime((string) $lastLog)) >= ($intervalMin * 60)) {
        $insReading = $pdo->prepare(
            'INSERT INTO readings (room_id, temperature, humidity, temp_raw, humi_raw, rssi, recorded_at)
             VALUES (:rid, :t, :h, :tr, :hr, :rssi, :rec)'
        );
        $insReading->execute([
            ':rid'  => $roomId,
            ':t'    => $temperature,
            ':h'    => $humidity,
            ':tr'   => $tempRaw,
            ':hr'   => $humiRaw,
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
                'INSERT IGNORE INTO scheduled_logs (room_id, log_date, schedule_slot, temperature, humidity, status, recorded_at)
                 VALUES (:rid, :ldate, :slot, :t, :h, :st, :rec)'
            );
            $insSched->execute([
                ':rid'   => $roomId,
                ':ldate' => $today,
                ':slot'  => $slot,
                ':t'     => $temperature,
                ':h'     => $humidity,
                ':st'    => $statusSlot,
                ':rec'   => $nowStr,
            ]);
            if ($insSched->rowCount() > 0) {
                $scheduleLogged = $slot;
            }
        }
    }

    // 3. Evaluasi ambang batas & pencatatan alert tanpa duplikasi spam
    $alertsTriggered = [];
    $checks = [];
    if ($temperature > $tempMax) {
        $checks[] = ['TEMPERATURE', 'HIGH', $temperature, $tempMax, sprintf('Suhu %s terlalu tinggi (%.1f°C > batas %.1f°C)', $room['name'], $temperature, $tempMax)];
    } elseif ($temperature < $tempMin) {
        $checks[] = ['TEMPERATURE', 'LOW', $temperature, $tempMin, sprintf('Suhu %s terlalu rendah (%.1f°C < batas %.1f°C)', $room['name'], $temperature, $tempMin)];
    }

    if ($humidity > $humiMax) {
        $checks[] = ['HUMIDITY', 'HIGH', $humidity, $humiMax, sprintf('Kelembaban %s terlalu tinggi (%.1f%% > batas %.1f%%)', $room['name'], $humidity, $humiMax)];
    } elseif ($humidity < $humiMin) {
        $checks[] = ['HUMIDITY', 'LOW', $humidity, $humiMin, sprintf('Kelembaban %s terlalu rendah (%.1f%% < batas %.1f%%)', $room['name'], $humidity, $humiMin)];
    }

    foreach ($checks as [$metric, $type, $measured, $threshold, $msg]) {
        $existing = $pdo->prepare(
            'SELECT id FROM alerts WHERE room_id = :rid AND metric = :m AND alert_type = :t AND is_acknowledged = 0 LIMIT 1'
        );
        $existing->execute([':rid' => $roomId, ':m' => $metric, ':t' => $type]);
        $existingId = $existing->fetchColumn();

        if ($existingId) {
            $updAlert = $pdo->prepare('UPDATE alerts SET measured_value = :mv, threshold_value = :tv, message = :msg WHERE id = :id');
            $updAlert->execute([':mv' => $measured, ':tv' => $threshold, ':msg' => $msg, ':id' => $existingId]);
        } else {
            $insAlert = $pdo->prepare(
                'INSERT INTO alerts (room_id, metric, alert_type, measured_value, threshold_value, message, created_at)
                 VALUES (:rid, :m, :t, :mv, :tv, :msg, :created)'
            );
            $insAlert->execute([
                ':rid'     => $roomId,
                ':m'       => $metric,
                ':t'       => $type,
                ':mv'      => $measured,
                ':tv'      => $threshold,
                ':msg'     => $msg,
                ':created' => $nowStr,
            ]);
            $alertsTriggered[] = $msg;
        }
    }

    jsonResponse([
        'ok'              => true,
        'server_time'     => $nowStr,
        'room_code'       => $roomCode,
        'room_name'       => $room['name'],
        'logged_reading'  => $loggedReading,
        'schedule_logged' => $scheduleLogged,
        'alerts_new'      => count($alertsTriggered),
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
