<?php
// Выдача видео категории браузеру. Данные берутся из БД через внутренний API;
// служебный токен остаётся на сервере магазина и в браузер не попадает.
// Заголовок Range браузера передаётся в API, чтобы работала перемотка (ответ 206).
session_start();
$loggedIn = isset($_SESSION['user_id']);
session_write_close(); // не блокируем параллельные запросы

header('X-Content-Type-Options: nosniff');

function videoFail(int $status): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit('Video unavailable');
}

if (!$loggedIn) {
    videoFail(401);
}

$categoryId = filter_var(
    $_GET['category_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($categoryId === false || $categoryId === null) {
    videoFail(400);
}

ob_start(); // отбрасываем случайный вывод (пустые строки) из config/api_client.php
require_once __DIR__ . '/config/api_client.php';
ob_end_clean();

// Единственный разрешённый адрес API — category-video.php с целочисленным ID
$url = SHOP_API_URL . 'category-video.php?category_id=' . $categoryId;

$headers = ['Authorization: Bearer ' . SHOP_API_TOKEN];
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=\d*-\d*$/', trim($_SERVER['HTTP_RANGE']))) {
    $headers[] = 'Range: ' . trim($_SERVER['HTTP_RANGE']);
}

$resp = ['content_type' => '', 'content_range' => ''];
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_HEADERFUNCTION => function ($curl, string $header) use (&$resp): int {
        if (stripos($header, 'Content-Type:') === 0) {
            $resp['content_type'] = strtolower(trim(explode(';', substr($header, 13))[0]));
        } elseif (stripos($header, 'Content-Range:') === 0) {
            $resp['content_range'] = trim(substr($header, 14));
        }
        return strlen($header);
    },
]);
$body = curl_exec($ch);
$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($body === false) {
    videoFail(502);
}
if ($status === 404) {
    videoFail(404);
}
if ($status === 416) {
    http_response_code(416);
    if ($resp['content_range'] !== '') {
        header('Content-Range: ' . $resp['content_range']);
    }
    exit;
}
if (($status !== 200 && $status !== 206) || $resp['content_type'] !== 'video/mp4' || $body === '') {
    error_log('category-video proxy: API status ' . $status . ' for category ' . $categoryId);
    videoFail(502);
}

http_response_code($status);
header('Content-Type: video/mp4');
header('Accept-Ranges: bytes');
header('Content-Length: ' . strlen($body));
if ($status === 206 && $resp['content_range'] !== '') {
    header('Content-Range: ' . $resp['content_range']);
}
header('Cache-Control: private, max-age=300');
echo $body;
