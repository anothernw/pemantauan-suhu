<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/auth.php';

if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$error = '';
$mode = 'login'; // login | create | blocked | install

try {
    $pdo = getDb();
    $hasUser = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
    if (!$hasUser) {
        $mode = isServerPcRequest() ? 'create' : 'blocked';
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $mode !== 'blocked') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if (!isValidCsrf((string) ($_POST['csrf'] ?? ''))) {
            $error = 'Sesi formulir kedaluwarsa. Silakan coba lagi.';
        } elseif ($mode === 'create') {
            if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
                $error = 'Username 3–50 karakter: huruf, angka, titik, garis bawah, atau strip.';
            } elseif (strlen($password) < MIN_PASSWORD_LENGTH) {
                $error = 'Password minimal ' . MIN_PASSWORD_LENGTH . ' karakter.';
            } elseif ($password !== (string) ($_POST['password2'] ?? '')) {
                $error = 'Ulangi password tidak sama.';
            } else {
                $ins = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (:u, :p)');
                $ins->execute([':u' => $username, ':p' => password_hash($password, PASSWORD_DEFAULT)]);
                loginUser(['id' => $pdo->lastInsertId(), 'username' => $username]);
                header('Location: index.php');
                exit;
            }
        } else {
            $stmt = $pdo->prepare('SELECT * FROM users WHERE username = :u LIMIT 1');
            $stmt->execute([':u' => $username]);
            $user = $stmt->fetch();

            if ($user && $user['locked_until'] !== null && strtotime($user['locked_until']) > time()) {
                $error = 'Terlalu banyak percobaan. Coba lagi dalam 1 menit.';
            } elseif ($user && password_verify($password, $user['password_hash'])) {
                $pdo->prepare('UPDATE users SET failed_count = 0, locked_until = NULL WHERE id = :id')->execute([':id' => $user['id']]);
                loginUser($user);
                header('Location: index.php');
                exit;
            } else {
                if ($user) {
                    $failed = (int) $user['failed_count'] + 1;
                    $lock = $failed >= MAX_LOGIN_FAILURES;
                    $pdo->prepare('UPDATE users SET failed_count = :f, locked_until = :l WHERE id = :id')->execute([
                        ':f'  => $lock ? 0 : $failed,
                        ':l'  => $lock ? date('Y-m-d H:i:s', time() + LOGIN_LOCK_SEC) : null,
                        ':id' => $user['id'],
                    ]);
                }
                $error = 'Username atau password salah.';
            }
        }
    }
} catch (PDOException $e) {
    $mode = 'install';
}
$csrf = csrfToken();
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Masuk — ThermoGuard IoT</title>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body style="display:flex;align-items:center;justify-content:center;min-height:100vh;padding:16px;">
  <div class="card" style="width:100%;max-width:380px;">
    <div class="card-title" style="font-size:20px;margin-bottom:4px;">ThermoGuard IoT</div>
    <?php if ($mode === 'install'): ?>
      <p style="margin:12px 0;">Database belum terpasang, belum diperbarui, atau MySQL belum berjalan. Buka installer dari PC server.</p>
      <a class="btn btn-primary" href="database/install.php">Jalankan Installer Database</a>
    <?php elseif ($mode === 'blocked'): ?>
      <p style="margin:12px 0;">Akun admin belum dibuat. Buka halaman ini langsung dari PC server (<code>http://localhost/...</code>) untuk membuatnya.</p>
    <?php else: ?>
      <div class="page-subtitle" style="margin-bottom:16px;"><?= $mode === 'create' ? 'Buat akun admin pertama' : 'Masuk untuk membuka dashboard' ?></div>
      <?php if ($error !== ''): ?>
        <div role="alert" style="color:var(--red);font-weight:600;margin-bottom:12px;"><?= $h($error) ?></div>
      <?php endif; ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <div class="field" style="margin-bottom:12px;">
          <label for="username">Username</label>
          <input class="input" id="username" name="username" value="<?= $h((string) ($_POST['username'] ?? '')) ?>" autocomplete="username" required autofocus>
        </div>
        <div class="field" style="margin-bottom:12px;">
          <label for="password">Password</label>
          <input class="input" type="password" id="password" name="password" autocomplete="<?= $mode === 'create' ? 'new-password' : 'current-password' ?>" required>
        </div>
        <?php if ($mode === 'create'): ?>
          <div class="field" style="margin-bottom:12px;">
            <label for="password2">Ulangi Password</label>
            <input class="input" type="password" id="password2" name="password2" autocomplete="new-password" required>
          </div>
        <?php endif; ?>
        <button class="btn btn-primary" type="submit" style="width:100%;justify-content:center;"><?= $mode === 'create' ? 'Buat Akun & Masuk' : 'Masuk' ?></button>
      </form>
    <?php endif; ?>
  </div>
</body>
</html>
