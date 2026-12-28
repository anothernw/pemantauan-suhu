<?php
/**
 * Installer & pembaruan skema database (browser di PC server, atau CLI: php database/install.php).
 * Aman dijalankan berulang: data yang sudah ada tidak dihapus.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

$isCli = PHP_SAPI === 'cli';

if (!$isCli && !isServerPcRequest()) {
    http_response_code(403);
    exit('Installer hanya bisa dibuka langsung dari PC server (http://localhost/...).');
}

/**
 * Menambahkan kolom baru pada database yang dipasang sebelum versi ini.
 */
function addMissingColumns(PDO $pdo): int
{
    $limits = [
        'temp_min' => 'DECIMAL(5,2) DEFAULT NULL',
        'temp_max' => 'DECIMAL(5,2) DEFAULT NULL',
        'humi_min' => 'DECIMAL(5,2) DEFAULT NULL',
        'humi_max' => 'DECIMAL(5,2) DEFAULT NULL',
    ];
    $simulated = ['is_simulated' => 'TINYINT(1) NOT NULL DEFAULT 0'];
    $wanted = [
        'rooms'          => $simulated + ['sensor_ok' => 'TINYINT(1) NOT NULL DEFAULT 1'],
        'readings'       => $limits + $simulated,
        'scheduled_logs' => $limits,
        'alerts'         => ['resolved_at' => 'DATETIME DEFAULT NULL', 'open_key' => 'VARCHAR(64) DEFAULT NULL'],
    ];

    $added = 0;
    $new = [];
    foreach ($wanted as $table => $columns) {
        $existing = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($columns as $name => $definition) {
            if (!in_array($name, $existing, true)) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
                $added++;
                $new[] = "{$table}.{$name}";
            }
        }
    }

    if (in_array('alerts.open_key', $new, true)) {
        $pdo->exec("ALTER TABLE `alerts`
            MODIFY `metric` ENUM('TEMPERATURE','HUMIDITY','CONNECTION','SENSOR') NOT NULL,
            MODIFY `alert_type` ENUM('HIGH','LOW','OFFLINE','ERROR') NOT NULL,
            MODIFY `measured_value` DECIMAL(5,2) DEFAULT NULL,
            MODIFY `threshold_value` DECIMAL(5,2) DEFAULT NULL,
            ADD UNIQUE KEY `uq_alerts_open_key` (`open_key`)");
        // Alert lama ditutup; bila kondisinya masih berlangsung, kiriman berikutnya membuka alert baru
        $pdo->exec('UPDATE `alerts` SET resolved_at = COALESCE(acknowledged_at, NOW())');
    }
    return $added;
}

function out(string $msg, bool $isError = false): void
{
    global $isCli;
    if ($isCli) {
        fwrite($isError ? STDERR : STDOUT, $msg . PHP_EOL);
    } else {
        $color = $isError ? '#dc2626' : '#0f766e';
        echo "<div style='font-family:system-ui,sans-serif;padding:8px 12px;margin:6px 0;border-left:4px solid {$color};background:#f8fafc;'>"
            . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')
            . "</div>";
    }
}

try {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', DB_HOST, DB_PORT);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $sql = file_get_contents(__DIR__ . '/schema.sql');
    if ($sql === false) {
        throw new RuntimeException('Gagal membaca file schema.sql');
    }

    // Hapus baris komentar SQL (-- ...) terlebih dahulu sebelum memecah query
    $sqlClean = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    $statements = array_filter(
        array_map('trim', preg_split('/;\s*(?:[\r\n]+|$)/', $sqlClean) ?: []),
        static fn(string $s): bool => $s !== ''
    );

    foreach ($statements as $stmt) {
        // Ruangan contoh hanya untuk pemasangan baru, agar ruangan yang sudah dihapus tidak muncul lagi
        if (str_starts_with($stmt, 'INSERT IGNORE INTO `rooms`')
            && (int) $pdo->query('SELECT COUNT(*) FROM rooms')->fetchColumn() > 0) {
            continue;
        }
        $pdo->exec($stmt);
    }
    $added = addMissingColumns($pdo);

    out('Instalasi database "' . DB_NAME . '" berhasil! Semua tabel sudah siap (' . $added . ' kolom baru ditambahkan).');
    if (!$isCli) {
        echo "<p style='font-family:system-ui,sans-serif;margin-top:16px;'><a href='../login.php' style='display:inline-block;padding:10px 18px;background:#0f766e;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;'>Lanjut ke Login Dashboard &rarr;</a></p>";
    }
} catch (Throwable $e) {
    out('Gagal menginstal database: ' . $e->getMessage(), true);
    if ($isCli) {
        exit(1);
    }
}
