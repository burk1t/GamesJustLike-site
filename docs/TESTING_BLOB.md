# SQL для проверок BLOB-изображений

Подключение: `mysql -h 127.0.0.1 -P 3307 -u root -p gamesjustlike`

```sql
-- 1. Структура и связи
SHOW CREATE TABLE product_images;

-- 2. Полнота импорта (ожидается 200 / 200 / 0 / 0)
SELECT (SELECT COUNT(*) FROM products) AS products,
       (SELECT COUNT(*) FROM product_images) AS images,
       (SELECT COUNT(*) FROM products p LEFT JOIN product_images i ON i.product_id = p.id
         WHERE i.id IS NULL) AS without_image,
       (SELECT COUNT(*) FROM product_images i LEFT JOIN products p ON p.id = i.product_id
         WHERE p.id IS NULL) AS orphans;
SELECT product_id, COUNT(*) FROM product_images GROUP BY product_id HAVING COUNT(*) > 1;

-- 3. Размер и хеш по фактическому содержимому BLOB (image_data в каталоге не выбирается)
SELECT product_id, mime_type, file_size, LENGTH(image_data) AS real_size,
       sha256, SHA2(image_data, 256) AS real_sha256,
       (file_size = LENGTH(image_data) AND sha256 = SHA2(image_data, 256)) AS ok
  FROM product_images WHERE product_id IN (1, 100, 200);
```

Хеш исходного файла: `sha256sum data-api/import/images/cover_0001.jpg` (Linux/macOS) или
`Get-FileHash -Algorithm SHA256 data-api\import\images\cover_0001.jpg` (PowerShell).

Остальные проверки (API, 401/400/404, замена, перезапуск) выполняются по заданию через
`curl.exe -i -H "Authorization: Bearer <токен>" "http://127.0.0.1:8081/v1/product-image.php?product_id=17" -o out.jpg`
(токен на скриншоте скрыть).
