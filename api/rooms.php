<?php
/**
 * Endpoint CRUD Manajemen Ruangan & Ambang Batas (GET, POST, PUT, DELETE).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/auth.php';

requireLoginApi();

try {
    $pdo = getDb();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $rooms = $pdo->query('SELECT * FROM rooms ORDER BY id ASC')->fetchAll();
        jsonResponse(['ok' => true, 'rooms' => $rooms]);
    }

    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) {
        $body = $_POST;
    }

    if ($method === 'POST') {
        $code = sanitizeRoomCode((string) ($body['code'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));
        if ($code === '' || $name === '') {
            jsonResponse(['ok' => false, 'error' => 'Kode ruangan dan nama ruangan wajib diisi.'], 400);
        }

        $variant = in_array(($body['device_variant'] ?? ''), ['esp32_touch', 'esp32_standalone', 'other'], true)
            ? $body['device_variant'] : 'esp32_touch';
        $sensor = in_array(strtoupper((string) ($body['sensor_type'] ?? '')), ['DHT22', 'SHT31', 'OTHER'], true)
            ? strtoupper((string) $body['sensor_type']) : 'DHT22';

        $tempMin = (float) ($body['temp_min'] ?? 18);
        $tempMax = (float) ($body['temp_max'] ?? 25);
        $humiMin = (float) ($body['humi_min'] ?? 40);
        $humiMax = (float) ($body['humi_max'] ?? 65);

        if ($tempMin >= $tempMax || $humiMin >= $humiMax) {
            jsonResponse(['ok' => false, 'error' => 'Nilai batas Minimum harus lebih kecil dari Maksimum.'], 400);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO rooms (code, name, description, device_variant, sensor_type, temp_min, temp_max, humi_min, humi_max)
             VALUES (:code, :name, :desc, :variant, :sensor, :tmin, :tmax, :hmin, :hmax)'
        );
        $stmt->execute([
            ':code'    => substr($code, 0, 50),
            ':name'    => substr($name, 0, 100),
            ':desc'    => substr(trim((string) ($body['description'] ?? '')), 0, 255),
            ':variant' => $variant,
            ':sensor'  => $sensor,
            ':tmin'    => $tempMin,
            ':tmax'    => $tempMax,
            ':hmin'    => $humiMin,
            ':hmax'    => $humiMax,
        ]);

        jsonResponse(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'message' => 'Ruangan berhasil ditambahkan.'], 201);
    }

    if ($method === 'PUT') {
        $id = (int) ($body['id'] ?? 0);
        $code = sanitizeRoomCode((string) ($body['code'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));

        if ($id <= 0 || $code === '' || $name === '') {
            jsonResponse(['ok' => false, 'error' => 'ID, kode, dan nama ruangan wajib diisi.'], 400);
        }

        $variant = in_array(($body['device_variant'] ?? ''), ['esp32_touch', 'esp32_standalone', 'other'], true)
            ? $body['device_variant'] : 'esp32_touch';
        $sensor = in_array(strtoupper((string) ($body['sensor_type'] ?? '')), ['DHT22', 'SHT31', 'OTHER'], true)
            ? strtoupper((string) $body['sensor_type']) : 'DHT22';

        $tempMin = (float) ($body['temp_min'] ?? 18);
        $tempMax = (float) ($body['temp_max'] ?? 25);
        $humiMin = (float) ($body['humi_min'] ?? 40);
        $humiMax = (float) ($body['humi_max'] ?? 65);

        if ($tempMin >= $tempMax || $humiMin >= $humiMax) {
            jsonResponse(['ok' => false, 'error' => 'Nilai batas Minimum harus lebih kecil dari Maksimum.'], 400);
        }

        $stmt = $pdo->prepare(
            'UPDATE rooms
             SET code = :code, name = :name, description = :desc, device_variant = :variant, sensor_type = :sensor,
                 temp_min = :tmin, temp_max = :tmax, humi_min = :hmin, humi_max = :hmax
             WHERE id = :id'
        );
        $stmt->execute([
            ':id'      => $id,
            ':code'    => substr($code, 0, 50),
            ':name'    => substr($name, 0, 100),
            ':desc'    => substr(trim((string) ($body['description'] ?? '')), 0, 255),
            ':variant' => $variant,
            ':sensor'  => $sensor,
            ':tmin'    => $tempMin,
            ':tmax'    => $tempMax,
            ':hmin'    => $humiMin,
            ':hmax'    => $humiMax,
        ]);

        jsonResponse(['ok' => true, 'message' => 'Data ruangan berhasil diperbarui.']);
    }

    if ($method === 'DELETE') {
        $id = (int) ($_GET['id'] ?? $body['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['ok' => false, 'error' => 'ID ruangan tidak valid.'], 400);
        }

        $stmt = $pdo->prepare('DELETE FROM rooms WHERE id = :id');
        $stmt->execute([':id' => $id]);
        jsonResponse(['ok' => true, 'message' => 'Ruangan dan riwayatnya berhasil dihapus.']);
    }

    jsonResponse(['ok' => false, 'error' => 'Metode HTTP tidak didukung.'], 405);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        jsonResponse(['ok' => false, 'error' => 'Kode ruangan sudah digunakan. Gunakan kode lain.'], 409);
    }
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
