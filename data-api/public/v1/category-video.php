<?php

/**
 * GET /v1/category-video.php?category_id=3
 * Возвращает двоичное видео основной категории из таблицы category_videos.
 * Для подкатегории и товара используется ID основной категории (subcategories.category_id).
 * Поддерживает заголовок Range (ответ 206 Partial Content) для перемотки.
 * Ошибки возвращаются в прежнем JSON-формате API.
 */

ob_start(); // отбрасываем случайный вывод (пустые строки) из подключаемых файлов

$config = require __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

header('X-Content-Type-Options: nosniff');

function respondError(int $status, string $code, string $message): void
{
    ob_end_clean();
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

$categoryId = filter_var(
    $_GET['category_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($categoryId === false || $categoryId === null) {
    respondError(400, 'BAD_REQUEST', 'Некорректный category_id');
}

try {
    $pdo = getDatabaseConnection();

    // метаданные без чтения самого BLOB
    $stmt = $pdo->prepare(
        'SELECT mime_type, file_size
           FROM category_videos
          WHERE category_id = :category_id'
    );
    $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
    $stmt->execute();
    $meta = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($meta === false) {
        $check = $pdo->prepare('SELECT 1 FROM categories WHERE id = :id');
        $check->bindValue(':id', $categoryId, PDO::PARAM_INT);
        $check->execute();

        if ($check->fetchColumn() === false) {
            respondError(404, 'CATEGORY_NOT_FOUND', 'Категория не найдена');
        }
        respondError(404, 'VIDEO_NOT_FOUND', 'Видео категории отсутствует');
    }

    // фактический размер считается по содержимому BLOB
    $sizeStmt = $pdo->prepare('SELECT LENGTH(video_data) FROM category_videos WHERE category_id = :category_id');
    $sizeStmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
    $sizeStmt->execute();
    $total = (int)$sizeStmt->fetchColumn();
    if ($total < 1) {
        respondError(404, 'VIDEO_NOT_FOUND', 'Видео категории отсутствует');
    }

    // ----- Range: bytes=start-end | bytes=start- | bytes=-suffix -----
    $start = 0;
    $end = $total - 1;
    $status = 200;

    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $r) || ($r[1] === '' && $r[2] === '')) {
            // непонятный Range игнорируем и отдаём файл целиком
        } else {
            if ($r[1] === '') {
                $start = max(0, $total - (int)$r[2]);
            } else {
                $start = (int)$r[1];
                if ($r[2] !== '') {
                    $end = min((int)$r[2], $total - 1);
                }
            }
            if ($start > $end || $start >= $total) {
                ob_end_clean();
                http_response_code(416);
                header('Content-Range: bytes */' . $total);
                exit;
            }
            $status = 206;
        }
    }

    $length = $end - $start + 1;

    // SUBSTRING по BLOB считает позиции с 1
    $dataStmt = $pdo->prepare(
        'SELECT SUBSTRING(video_data, :pos, :len) AS chunk
           FROM category_videos
          WHERE category_id = :category_id'
    );
    $dataStmt->bindValue(':pos', $start + 1, PDO::PARAM_INT);
    $dataStmt->bindValue(':len', $length, PDO::PARAM_INT);
    $dataStmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
    $dataStmt->execute();
    $bytes = (string)$dataStmt->fetchColumn();
} catch (Throwable $e) {
    error_log('category-video.php: ' . $e->getMessage());
    respondError(503, 'DATABASE_UNAVAILABLE', 'База данных временно недоступна');
}

ob_end_clean();
http_response_code($status);
header('Content-Type: ' . $meta['mime_type']);
header('Accept-Ranges: bytes');
header('Content-Length: ' . strlen($bytes));
if ($status === 206) {
    header("Content-Range: bytes $start-$end/$total");
}
header('Cache-Control: private, no-cache');
echo $bytes;
