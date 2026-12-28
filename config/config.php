<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

// Kredensial khusus server ini ditulis di config.local.php (tidak ikut ke Git); lihat config.example.php
if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}
defined('DB_HOST') || define('DB_HOST', getenv('THERMO_DB_HOST') ?: '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', getenv('THERMO_DB_PORT') ?: '3306');
defined('DB_NAME') || define('DB_NAME', getenv('THERMO_DB_NAME') ?: 'pemantauan_suhu');
defined('DB_USER') || define('DB_USER', getenv('THERMO_DB_USER') ?: 'root');
defined('DB_PASS') || define('DB_PASS', getenv('THERMO_DB_PASS') ?: '');
define('APP_VERSION', '1.0.0');

/**
 * Mengembalikan koneksi PDO singleton ke database MySQL.
 */
function getDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}

/**
 * Mengambil seluruh pengaturan sistem dari tabel settings sebagai associative array.
 */
function getAppSettings(PDO $pdo): array
{
    $defaults = [
        'site_name'           => 'ThermoGuard IoT',
        'institution_name'    => 'Sistem Pemantauan Suhu & Kelembaban Ruangan',
        'device_api_key'      => 'thermo-key-2026',
        'offline_timeout_sec' => '120',
        'log_interval_min'    => '5',
        'schedule_times'      => '08:00,14:00',
        'schedule_window_min' => '15',
    ];

    try {
        $stmt = $pdo->query('SELECT setting_key, setting_value FROM settings');
        foreach ($stmt->fetchAll() as $row) {
            $defaults[$row['setting_key']] = $row['setting_value'];
        }
    } catch (Throwable $e) {
        // Fallback ke default jika tabel belum dibuat
    }

    return $defaults;
}

/**
 * Mengirim respons JSON dengan status HTTP yang sesuai.
 */
function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Sanitasi kode ruangan agar hanya mengandung huruf, angka, underscore, dan dash.
 */
function sanitizeRoomCode(string $code): string
{
    $clean = strtolower(trim($code));
    $clean = preg_replace('/[^a-z0-9_-]/', '_', $clean) ?? '';
    $clean = preg_replace('/_+/', '_', $clean) ?? '';
    return trim(substr($clean, 0, 50), '_-');
}

/**
 * Menghitung status kondisi ruangan terhadap ambang batas.
 */
function evaluateRoomStatus(array $room, int $offlineTimeoutSec): array
{
    $now = time();
    $lastSeenTs = !empty($room['last_seen_at']) ? strtotime((string) $room['last_seen_at']) : 0;
    $secondsAgo = $lastSeenTs > 0 ? max(0, $now - $lastSeenTs) : null;
    $isOnline = $lastSeenTs > 0 && $secondsAgo <= $offlineTimeoutSec;

    $tempStatus = 'UNKNOWN';
    $humiStatus = 'UNKNOWN';

    if ($room['last_temp'] !== null) {
        $t = (float) $room['last_temp'];
        if ($t < (float) $room['temp_min']) {
            $tempStatus = 'LOW';
        } elseif ($t > (float) $room['temp_max']) {
            $tempStatus = 'HIGH';
        } else {
            $tempStatus = 'NORMAL';
        }
    }

    if ($room['last_humi'] !== null) {
        $h = (float) $room['last_humi'];
        if ($h < (float) $room['humi_min']) {
            $humiStatus = 'LOW';
        } elseif ($h > (float) $room['humi_max']) {
            $humiStatus = 'HIGH';
        } else {
            $humiStatus = 'NORMAL';
        }
    }

    $sensorOk = (int) ($room['sensor_ok'] ?? 1) === 1;
    if (!$sensorOk) {
        $tempStatus = $humiStatus = 'UNKNOWN';
    }

    $overall = 'OFFLINE';
    if ($isOnline) {
        $overall = ($tempStatus === 'NORMAL' && $humiStatus === 'NORMAL') ? 'NORMAL' : 'ALERT';
        if ($tempStatus === 'UNKNOWN' && $humiStatus === 'UNKNOWN') {
            $overall = 'NORMAL';
        }
        if (!$sensorOk) {
            $overall = 'SENSOR_ERROR';
        }
    } elseif ($lastSeenTs === 0) {
        $overall = 'NEVER_SEEN';
    }

    return [
        'is_online'   => $isOnline,
        'sensor_ok'   => $sensorOk,
        'seconds_ago' => $secondsAgo,
        'temp_status' => $tempStatus,
        'humi_status' => $humiStatus,
        'overall'     => $overall,
    ];
}
