<?php

/**
 * GET /v1/product-image.php?product_id=17
 * Возвращает двоичное изображение товара из таблицы product_images.
 * Ошибки возвращаются в прежнем JSON-формате API.
 */

ob_start(); // отбрасываем случайный вывод (пустые строки) из подключаемых файлов

$config = require __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

header('X-Content-Type-Options: nosniff');

function respondError(int $status, string $code, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(
        ['ok' => false, 'error' => ['code' => $code, 'message' => $message]],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respondError(405, 'METHOD_NOT_ALLOWED', 'Разрешён только GET');
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $matches) ||
    !hash_equals($config['api_token'], trim($matches[1]))) {
    respondError(401, 'UNAUTHORIZED', 'Требуется авторизация API');
}

$productId = filter_var(
    $_GET['product_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($productId === false || $productId === null) {
    respondError(400, 'BAD_REQUEST', 'Некорректный product_id');
}

try {
    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare(
        'SELECT mime_type, file_size, image_data
           FROM product_images
          WHERE product_id = :product_id'
    );
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false) {
        $check = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
        $check->bindValue(':id', $productId, PDO::PARAM_INT);
        $check->execute();

        if ($check->fetchColumn() === false) {
            respondError(404, 'PRODUCT_NOT_FOUND', 'Товар не найден');
        }
        respondError(404, 'IMAGE_NOT_FOUND', 'Изображение товара отсутствует');
    }
} catch (Throwable $e) {
    error_log('product-image.php: ' . $e->getMessage());
    respondError(503, 'DATABASE_UNAVAILABLE', 'База данных временно недоступна');
}

$bytes = (string)$row['image_data'];

ob_end_clean();
http_response_code(200);
header('Content-Type: ' . $row['mime_type']);
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-cache');
echo $bytes;