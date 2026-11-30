# Проверки видео категорий (BLOB)

Подключение: `mysql -h 127.0.0.1 -P 3307 -u root -p gamesjustlike`

```sql
-- 1. Структура и связи
SHOW CREATE TABLE category_videos;

-- 2. Полнота импорта (ожидается 8 / 8 / 0 / 0)
SELECT (SELECT COUNT(*) FROM categories) AS categories,
       (SELECT COUNT(*) FROM category_videos) AS videos,
       (SELECT COUNT(*) FROM categories c LEFT JOIN category_videos v ON v.category_id = c.id
         WHERE v.id IS NULL) AS without_video,
       (SELECT COUNT(*) FROM category_videos v LEFT JOIN categories c ON c.id = v.category_id
         WHERE c.id IS NULL) AS orphans;
SELECT category_id, COUNT(*) FROM category_videos GROUP BY category_id HAVING COUNT(*) > 1;

-- 3. Идентификаторы категорий и длина двоичных данных каждого файла
SELECT category_id, file_name, mime_type, file_size, LENGTH(video_data) AS real_size,
       (file_size = LENGTH(video_data) AND sha256 = SHA2(video_data, 256)) AS ok
  FROM category_videos ORDER BY category_id;
```

Размер исходного файла: `dir data-api\import\videos` (PowerShell: `(Get-Item data-api\import\videos\1.mp4).Length`).

Проверка API (токен на скриншоте скрыть):

```
curl.exe -i -H "Authorization: Bearer <токен>" "http://127.0.0.1:8081/v1/category-video.php?category_id=1" -o out.mp4
curl.exe -i -H "Authorization: Bearer <токен>" -H "Range: bytes=0-99" "http://127.0.0.1:8081/v1/category-video.php?category_id=1" -o part.bin
```

Ожидается: первый ответ — `200`, `Content-Type: video/mp4`; второй — `206`, `Content-Range: bytes 0-99/<размер>`, `Content-Length: 100`.
Для категории без записи — `404 VIDEO_NOT_FOUND`.
