<?php
// Выдача изображения товара браузеру. Данные берутся из БД через внутренний API;
// служебный токен остаётся на сервере магазина и в браузер не попадает.
session_start();
$loggedIn = isset($_SESSION['user_id']);
session_write_close(); // не блокируем параллельную загрузку десятков картинок

header('X-Content-Type-Options: nosniff');

function imageFail(int $status): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit('Image unavailable');
}

if (!$loggedIn) {
    imageFail(401);
}

$productId = filter_var(
    $_GET['product_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($productId === false || $productId === null) {
    imageFail(400);
}

ob_start(); // отбрасываем случайный вывод (пустые строки) из config/api_client.php
require_once __DIR__ . '/config/api_client.php';

// Единственный разрешённый адрес API — product-image.php с целочисленным ID
$result = apiBinaryRequest('product-image.php?product_id=' . $productId);
ob_end_clean();

if ($result['status'] === 404) {
    imageFail(404);
}
if ($result['status'] !== 200
    || !in_array($result['content_type'], ['image/jpeg', 'image/png', 'image/webp'], true)
    || $result['body'] === '') {
    error_log('product-image proxy: API status ' . $result['status'] . ' for product ' . $productId);
    imageFail(502);
}

header('Content-Type: ' . $result['content_type']);
header('Content-Length: ' . strlen($result['body']));
header('Cache-Control: private, max-age=300');
echo $result['body'];