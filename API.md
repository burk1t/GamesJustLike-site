# GamesJustLike Data API — маршрут изображений товаров

База: `http://127.0.0.1:8081/v1/`. Остальные маршруты и структуры JSON не менялись.

## GET /v1/product-image.php

Возвращает двоичное изображение товара, сохранённое в таблице `product_images` (BLOB).

| Параметр | Где | Описание |
|---|---|---|
| `product_id` | query | ID товара, целое ≥ 1 |
| `Authorization: Bearer <токен>` | заголовок | служебный токен API |

Пример: `GET /v1/product-image.php?product_id=17`

**Успех — HTTP 200**: тело ответа — исходные байты BLOB (не JSON, без Base64).
Заголовки: `Content-Type` — сохранённый MIME-тип (`image/jpeg`, `image/png` или `image/webp`),
`Content-Length` — число байтов тела, `X-Content-Type-Options: nosniff`.

**Ошибки** — прежний JSON `{"ok": false, "error": {"code": "...", "message": "..."}}`:

| HTTP | code | Причина |
|---|---|---|
| 400 | `BAD_REQUEST` | `product_id` отсутствует или не целое положительное число |
| 401 | `UNAUTHORIZED` | нет или неверен служебный токен |
| 404 | `PRODUCT_NOT_FOUND` / `IMAGE_NOT_FOUND` | товара нет / у товара нет изображения |
| 405 | `METHOD_NOT_ALLOWED` | метод не GET (заголовок `Allow: GET`) |
| 503 | `DATABASE_UNAVAILABLE` | база данных недоступна |

SQL, секреты и внутренние пути в ответах не раскрываются.

## Маршрут магазина

`GET /product-image.php?product_id=17` (PHP-магазин) — требует вход пользователя, вызывает
`product-image.php` внутреннего API через cURL с токеном, который хранится только на сервере,
и передаёт браузеру байты с MIME-типом. Проксируется только этот один адрес с целочисленным ID.
Ошибки: 401 (нет сессии), 400 (неверный ID), 404 (нет изображения), 502 (сбой API).
При ошибке карточка показывает `images/no-image.svg`.

## Служебный импорт (только CLI)

```
cd data-api
php tools/import_images.php                 # загрузка, режим skip
php tools/import_images.php --mode=replace  # замена изменившихся изображений
php tools/import_images.php --map=import/one.csv --mode=replace --only=17
php tools/import_images.php --dry-run       # только проверка файлов
php tools/import_images.php --verify        # LENGTH и SHA2 по содержимому BLOB
```

## GET /v1/category-video.php

Возвращает двоичное видео основной категории из таблицы `category_videos` (BLOB). Один ролик на категорию,
его используют все товары категории и её подкатегорий.

| Параметр | Где | Описание |
|---|---|---|
| `category_id` | query | ID основной категории, целое ≥ 1 |
| `Authorization: Bearer <токен>` | заголовок | служебный токен API |
| `Range: bytes=a-b` | заголовок, необязательно | запрос диапазона байтов для перемотки |

**Успех** — HTTP 200 (весь файл) или 206 (диапазон): тело — исходные байты BLOB (не JSON, не Base64).
Заголовки: `Content-Type: video/mp4`, `Content-Length`, `Accept-Ranges: bytes`, для 206 — `Content-Range`.

**Ошибки** (JSON как в остальных маршрутах): 400 `BAD_REQUEST`, 401 `UNAUTHORIZED`, 404 `CATEGORY_NOT_FOUND` /
`VIDEO_NOT_FOUND`, 405 `METHOD_NOT_ALLOWED`, 416 (неверный диапазон), 503 `DATABASE_UNAVAILABLE`.

Маршрут магазина: `GET /category-video.php?category_id=3` — требует вход пользователя, вызывает API с токеном
на сервере и передаёт браузеру байты (с поддержкой `Range`). В карточке товара (`product.php`) используется
`<video controls preload="metadata" src="category-video.php?category_id=...">`.

Импорт (только CLI): `cd data-api && php tools/import_videos.php` (`--mode=replace`, `--dry-run`, `--verify`).
