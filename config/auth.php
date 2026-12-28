<?php
/**
 * Autentikasi dashboard: sesi login, token CSRF, dan pembatasan akses halaman/API.
 * api/ingest.php TIDAK memakai file ini karena ESP32 diverifikasi dengan API key.
 */
declare(strict_types=1);

const SESSION_LIFETIME_SEC = 28800; // 8 jam
const MIN_PASSWORD_LENGTH  = 8;
const MAX_LOGIN_FAILURES   = 5;
const LOGIN_LOCK_SEC       = 60;

function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME_SEC);
    ini_set('session.use_strict_mode', '1');
    session_name('THERMOGUARD_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => ($_SERVER['HTTPS'] ?? '') === 'on',
    ]);
    session_start();
}

function csrfToken(): string
{
    startAppSession();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function isValidCsrf(string $token): bool
{
    startAppSession();
    return !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function isLoggedIn(): bool
{
    startAppSession();
    return !empty($_SESSION['user_id']);
}

function loginUser(array $user): void
{
    startAppSession();
    session_regenerate_id(true);
    $_SESSION['user_id']  = (int) $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['csrf']     = bin2hex(random_bytes(32));
}

/** Untuk halaman HTML: alihkan ke login bila belum masuk. */
function requireLoginPage(): void
{
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
    header('Cache-Control: no-store');
}

/** Untuk endpoint API: 401 bila belum masuk, 403 bila token CSRF salah pada permintaan yang mengubah data. */
function requireLoginApi(): void
{
    if (!isLoggedIn()) {
        jsonResponse(['ok' => false, 'error' => 'Silakan login terlebih dahulu.'], 401);
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true) && !isValidCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        jsonResponse(['ok' => false, 'error' => 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.'], 403);
    }
    // Lepas kunci sesi agar permintaan lain dari browser yang sama tidak saling menunggu
    session_write_close();
}

/** True hanya bila diakses langsung dari PC server (bukan dari LAN atau lewat tunnel/proxy). */
function isServerPcRequest(): bool
{
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_FORWARDED'])) {
        return false;
    }
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $remote !== ''
        && (in_array($remote, ['127.0.0.1', '::1'], true) || $remote === ($_SERVER['SERVER_ADDR'] ?? ''));
}
