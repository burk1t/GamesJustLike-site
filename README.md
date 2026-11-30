# GameJustLike

**Каталог видеоигр с фильтрами и коллекция браузерных мини-игр.**

🌐 **Опубликованный сайт:** https://burk1t.github.io/GamesJustLike-site/

## Страницы

- **`index.html`** — каталог игр с поиском, фильтрами и сравнением.
- **`games.html`** — список онлайн-игр.
- **`snake.html`** — игра «Змейка».
- **`rps.html`** — игра «Камень-ножницы-бумага».

## Технологии

- HTML5
- CSS3 (Grid, Flexbox, медиазапросы)
- JavaScript (фильтрация, поиск, localStorage, игры)

## Локальный запуск

Открыть `index.html` в браузере или запустить локальный сервер:

```bash
python -m http.server 8000
```

После запуска открыть в браузере:

http://localhost:8000

## GitHub Pages

Проект опубликован с помощью GitHub Pages.

Ссылка на сайт: https://burk1t.github.io/GamesJustLike-site/

## Изображения товаров в БД (BLOB)

Изображения хранятся в таблице `product_images` (`MEDIUMBLOB`), отдаются API-маршрутом
`/v1/product-image.php` и показываются магазином через `product-image.php`. Подробности — в [API.md](API.md).

Порядок запуска (из каталога проекта):

1. Резервная копия БД и применение `data-api/sql/2026-11-27_add_product_images.sql`.
2. `python tools/make_covers.py` — обложки и `data-api/import/mapping.csv` (нужны `GJL_API_TOKEN` и запущенный API).
3. `cd data-api && php tools/import_images.php`, затем `php tools/import_images.php --verify`.
4. Проверки — в [docs/TESTING_BLOB.md](docs/TESTING_BLOB.md).

## Видео категорий в БД (BLOB)

Ролики основных категорий хранятся в таблице `category_videos` (`MEDIUMBLOB`), отдаются API-маршрутом
`/v1/category-video.php` и воспроизводятся в карточке товара через `category-video.php`. Подробности — в [API.md](API.md).

Порядок запуска (из каталога проекта):

1. Резервная копия БД и применение `data-api/sql/2026-11-30_add_category_videos.sql` (нужен `max_allowed_packet` ≥ 16M).
2. Положить MP4 (H.264/AAC, ≤ 60 с, ≤ 10 МБ) в `data-api/import/videos/` и описать в `data-api/import/mapping_videos.csv` (`category_id,filename`).
3. `cd data-api && php tools/import_videos.php`, затем `php tools/import_videos.php --verify`.
4. Проверки — в [docs/TESTING_VIDEO.md](docs/TESTING_VIDEO.md).
