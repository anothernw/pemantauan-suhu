<?php
// Salin file ini menjadi config.local.php (di folder yang sama) lalu sesuaikan kredensial MySQL Anda.
// Tidak perlu dibuat bila memakai bawaan Laragon (root tanpa password).
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'pemantauan_suhu');
define('DB_USER', 'root');
define('DB_PASS', '');
