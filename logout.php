<?php
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isValidCsrf((string) ($_POST['csrf'] ?? ''))) {
    $_SESSION = [];
    session_regenerate_id(true);
}
header('Location: login.php');
