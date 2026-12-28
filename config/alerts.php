<?php
/**
 * Siklus hidup alert. Satu kejadian = satu baris selama kondisinya masih berlangsung:
 *   - dibuka  : open_key terisi ("ruangan:metrik:jenis", unik) sehingga tidak ada duplikat
 *   - ditutup : resolved_at terisi otomatis saat kondisi kembali normal, open_key dikosongkan
 * is_acknowledged hanya menandai bahwa petugas sudah melihatnya; tidak menutup kejadian.
 */
declare(strict_types=1);

const TEMP_HYSTERESIS = 0.3; // °C di dalam batas sebelum alert suhu dianggap selesai
const HUMI_HYSTERESIS = 1.0; // %RH

function alertKey(int $roomId, string $metric, string $type): string
{
    return "{$roomId}:{$metric}:{$type}";
}

/**
 * Membuka alert, atau memperbarui yang sedang berlangsung bila nilainya lebih buruk.
 * Mengembalikan true hanya bila alert baru dibuat.
 */
function openAlert(PDO $pdo, int $roomId, string $metric, string $type, string $message, ?float $value = null, ?float $limit = null): bool
{
    $now = date('Y-m-d H:i:s');
    $key = alertKey($roomId, $metric, $type);
    $ins = $pdo->prepare(
        'INSERT IGNORE INTO alerts (room_id, metric, alert_type, measured_value, threshold_value, message, open_key, created_at)
         VALUES (:rid, :m, :t, :mv, :tv, :msg, :k, :created)'
    );
    $ins->execute([
        ':rid' => $roomId, ':m' => $metric, ':t' => $type, ':mv' => $value, ':tv' => $limit,
        ':msg' => mb_substr($message, 0, 255), ':k' => $key, ':created' => $now,
    ]);
    if ($ins->rowCount() > 0) {
        return true;
    }

    if ($value !== null) {
        $worse = $type === 'LOW' ? 'measured_value > :mv2' : 'measured_value < :mv2';
        $pdo->prepare("UPDATE alerts SET measured_value = :mv, threshold_value = :tv, message = :msg WHERE open_key = :k AND {$worse}")
            ->execute([':mv' => $value, ':mv2' => $value, ':tv' => $limit, ':msg' => mb_substr($message, 0, 255), ':k' => $key]);
    }
    return false;
}

function closeAlert(PDO $pdo, int $roomId, string $metric, string $type): void
{
    $pdo->prepare('UPDATE alerts SET resolved_at = :now, open_key = NULL WHERE open_key = :k')
        ->execute([':now' => date('Y-m-d H:i:s'), ':k' => alertKey($roomId, $metric, $type)]);
}

/**
 * Membuka/menutup alert suhu & kelembaban sesuai pembacaan terbaru. Mengembalikan jumlah alert baru.
 */
function syncThresholdAlerts(PDO $pdo, array $room, float $temperature, float $humidity, string $prefix = ''): int
{
    $roomId = (int) $room['id'];
    $new = 0;
    $metrics = [
        ['TEMPERATURE', 'Suhu', '°C', $temperature, (float) $room['temp_min'], (float) $room['temp_max'], TEMP_HYSTERESIS],
        ['HUMIDITY', 'Kelembaban', '%', $humidity, (float) $room['humi_min'], (float) $room['humi_max'], HUMI_HYSTERESIS],
    ];
    foreach ($metrics as [$metric, $label, $unit, $value, $min, $max, $margin]) {
        $margin = min($margin, ($max - $min) / 4);
        if ($value > $max) {
            $msg = sprintf('%s%s %s terlalu tinggi (%.1f%s > batas %.1f%s)', $prefix, $label, $room['name'], $value, $unit, $max, $unit);
            $new += (int) openAlert($pdo, $roomId, $metric, 'HIGH', $msg, $value, $max);
        } elseif ($value <= $max - $margin) {
            closeAlert($pdo, $roomId, $metric, 'HIGH');
        }
        if ($value < $min) {
            $msg = sprintf('%s%s %s terlalu rendah (%.1f%s < batas %.1f%s)', $prefix, $label, $room['name'], $value, $unit, $min, $unit);
            $new += (int) openAlert($pdo, $roomId, $metric, 'LOW', $msg, $value, $min);
        } elseif ($value >= $min + $margin) {
            closeAlert($pdo, $roomId, $metric, 'LOW');
        }
    }
    return $new;
}

/**
 * Membuka alert untuk perangkat asli yang berhenti mengirim data. Ditutup oleh ingest.php saat data masuk lagi.
 * Dipanggil dari dashboard, ingest (perangkat lain), dan cron.
 */
function syncOfflineAlerts(PDO $pdo, int $timeoutSec): void
{
    $stmt = $pdo->prepare(
        'SELECT r.id, r.name, r.last_seen_at FROM rooms r
         LEFT JOIN alerts a ON a.open_key = CONCAT(r.id, ":CONNECTION:OFFLINE")
         WHERE r.is_active = 1 AND r.is_simulated = 0 AND r.last_seen_at < :limit AND a.id IS NULL'
    );
    $stmt->execute([':limit' => date('Y-m-d H:i:s', time() - $timeoutSec)]);
    foreach ($stmt->fetchAll() as $r) {
        openAlert($pdo, (int) $r['id'], 'CONNECTION', 'OFFLINE', sprintf(
            'Perangkat %s offline, data terakhir %s',
            $r['name'],
            date('d/m/Y H:i', strtotime($r['last_seen_at']))
        ));
    }
}
