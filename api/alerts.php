<?php
/**
 * Endpoint GET daftar alert & POST konfirmasi (acknowledge) alert.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

requireLoginApi();

try {
    $pdo = getDb();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $status = $_GET['status'] ?? 'all';
        $sql = 'SELECT a.*, r.name AS room_name, r.code AS room_code
                FROM alerts a
                JOIN rooms r ON r.id = a.room_id';
        if ($status === 'active') {
            $sql .= ' WHERE a.resolved_at IS NULL';
        } elseif ($status === 'unacknowledged') {
            $sql .= ' WHERE a.is_acknowledged = 0';
        } elseif ($status === 'resolved') {
            $sql .= ' WHERE a.resolved_at IS NOT NULL';
        }
        $sql .= ' ORDER BY (a.resolved_at IS NULL) DESC, a.created_at DESC LIMIT 200';
        $rows = $pdo->query($sql)->fetchAll();
        jsonResponse(['ok' => true, 'alerts' => $rows]);
    }

    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $action = $body['action'] ?? 'ack';

        if ($action === 'ack_all') {
            $pdo->exec('UPDATE alerts SET is_acknowledged = 1, acknowledged_at = NOW() WHERE is_acknowledged = 0');
            jsonResponse(['ok' => true, 'message' => 'Semua peringatan telah ditandai dilihat.']);
        }

        $id = (int) ($body['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['ok' => false, 'error' => 'ID peringatan tidak valid.'], 400);
        }

        $stmt = $pdo->prepare('UPDATE alerts SET is_acknowledged = 1, acknowledged_at = NOW() WHERE id = :id');
        $stmt->execute([':id' => $id]);
        jsonResponse(['ok' => true, 'message' => 'Peringatan telah ditandai dilihat.']);
    }

    jsonResponse(['ok' => false, 'error' => 'Metode tidak didukung.'], 405);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
