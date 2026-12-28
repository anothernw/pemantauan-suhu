<?php
/**
 * Installer Database Otomatis (bisa dijalankan lewat browser atau CLI: php database/install.php)
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

$isCli = PHP_SAPI === 'cli';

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
        $pdo->exec($stmt);
    }

    out('Instalasi database "' . DB_NAME . '" berhasil! Semua tabel dan data awal sudah siap.');
    if (!$isCli) {
        echo "<p style='font-family:system-ui,sans-serif;margin-top:16px;'><a href='../index.php' style='display:inline-block;padding:10px 18px;background:#0f766e;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;'>Buka Dashboard ThermoGuard IoT &rarr;</a></p>";
    }
} catch (Throwable $e) {
    out('Gagal menginstal database: ' . $e->getMessage(), true);
    if ($isCli) {
        exit(1);
    }
}
