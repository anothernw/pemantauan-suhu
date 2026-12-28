<?php
/**
 * Script Cron / Windows Task Scheduler untuk pencatatan jadwal tetap harian (mis. 08:00 & 14:00).
 * Jalankan setiap 5 menit via Windows Task Scheduler:
 *   C:\laragon\bin\php\php-8.3.16-Win32-vs16-x64\php.exe C:\laragon\www\pemantauan-suhu\cron\record_schedule.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

try {
    $pdo = getDb();
    $settings = getAppSettings($pdo);

    $timeoutSec = max(30, (int) ($settings['offline_timeout_sec'] ?? 120));
    $windowMin  = max(1, min(59, (int) ($settings['schedule_window_min'] ?? 15)));
    $slots      = array_filter(array_map('trim', explode(',', (string) ($settings['schedule_times'] ?? '08:00,14:00'))));

    $today = date('Y-m-d');
    $nowTs = time();
    $nowStr = date('Y-m-d H:i:s');
    $inserted = 0;

    foreach ($slots as $slot) {
        if (!preg_match('/^\d{2}:\d{2}$/', $slot)) {
            continue;
        }
        $slotTs = strtotime("{$today} {$slot}:00");
        if ($slotTs === false || $nowTs < $slotTs || ($nowTs - $slotTs) > ($windowMin * 60)) {
            continue;
        }

        $rooms = $pdo->query('SELECT * FROM rooms WHERE is_active = 1')->fetchAll();
        foreach ($rooms as $r) {
            if ($r['last_temp'] === null || $r['last_humi'] === null || empty($r['last_seen_at'])) {
                continue;
            }
            // Pastikan data terakhir masih segar (tidak kadaluwarsa > 2x timeout)
            if (($nowTs - strtotime((string) $r['last_seen_at'])) > ($timeoutSec * 2)) {
                continue;
            }

            $t = (float) $r['last_temp'];
            $h = (float) $r['last_humi'];
            $status = ($t < (float) $r['temp_min'] || $t > (float) $r['temp_max'] || $h < (float) $r['humi_min'] || $h > (float) $r['humi_max'])
                ? 'WARNING' : 'NORMAL';

            $stmt = $pdo->prepare(
                'INSERT IGNORE INTO scheduled_logs (room_id, log_date, schedule_slot, temperature, humidity, status, recorded_at)
                 VALUES (:rid, :ldate, :slot, :t, :h, :st, :rec)'
            );
            $stmt->execute([
                ':rid'   => $r['id'],
                ':ldate' => $today,
                ':slot'  => $slot,
                ':t'     => $t,
                ':h'     => $h,
                ':st'    => $status,
                ':rec'   => $nowStr,
            ]);
            if ($stmt->rowCount() > 0) {
                $inserted++;
            }
        }
    }

    echo sprintf("[%s] Cron jadwal selesai. Tercatat baru: %d baris.\n", $nowStr, $inserted);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error cron: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
