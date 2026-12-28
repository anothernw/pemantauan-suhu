<?php
/**
 * Lupa password? Jalankan dari terminal PC server: php database/reset_password.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya bisa dijalankan dari terminal.');
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

echo 'Username: ';
$username = trim((string) fgets(STDIN));
echo 'Password baru (terlihat saat diketik): ';
$password = rtrim((string) fgets(STDIN), "\r\n");

if (strlen($password) < MIN_PASSWORD_LENGTH) {
    fwrite(STDERR, 'Password minimal ' . MIN_PASSWORD_LENGTH . " karakter.\n");
    exit(1);
}
$stmt = getDb()->prepare('UPDATE users SET password_hash = :p, failed_count = 0, locked_until = NULL WHERE username = :u');
$stmt->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':u' => $username]);
if ($stmt->rowCount() === 0) {
    fwrite(STDERR, "Username tidak ditemukan.\n");
    exit(1);
}
echo "Password berhasil diganti.\n";
