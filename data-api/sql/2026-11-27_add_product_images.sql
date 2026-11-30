-- GamesJustLike: хранение изображений товаров в БД (BLOB)
-- Миграция НЕ изменяет и не удаляет существующие таблицы и данные.
--
-- ПЕРЕД ЗАПУСКОМ сделать резервную копию:
--   mysqldump -h 127.0.0.1 -P 3307 -u root -p --single-transaction gamesjustlike > backup_before_images.sql
--
-- Запуск:
--   mysql -h 127.0.0.1 -P 3307 -u root -p gamesjustlike < data-api/sql/2026-11-27_add_product_images.sql
--
-- Типы: products.id = INT (знаковый), поэтому product_id тоже INT.
-- MEDIUMBLOB вмещает до 16 МиБ, что с запасом покрывает лимит 1 МиБ (1 048 576 байт);
-- обычный BLOB (64 КиБ) для изображений не подходит.

CREATE TABLE IF NOT EXISTS `product_images` (
  `id`         INT          NOT NULL AUTO_INCREMENT,
  `product_id` INT          NOT NULL,
  `image_data` MEDIUMBLOB   NOT NULL,
  `mime_type`  VARCHAR(50)  NOT NULL,
  `file_size`  INT UNSIGNED NOT NULL,
  `sha256`     CHAR(64)     NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  -- одно основное изображение на товар
  UNIQUE KEY `uq_product_images_product` (`product_id`),
  CONSTRAINT `fk_product_images_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_product_images_mime`
    CHECK (`mime_type` IN ('image/jpeg', 'image/png', 'image/webp')),
  CONSTRAINT `chk_product_images_size`
    CHECK (`file_size` BETWEEN 1 AND 1048576)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
