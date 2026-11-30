-- GamesJustLike: хранение видеороликов основных категорий в БД (BLOB)
-- Миграция НЕ изменяет и не удаляет существующие таблицы и данные.
--
-- ПЕРЕД ЗАПУСКОМ сделать резервную копию:
--   mysqldump -h 127.0.0.1 -P 3307 -u root -p --single-transaction gamesjustlike > backup_before_videos.sql
--
-- Запуск:
--   mysql -h 127.0.0.1 -P 3307 -u root -p gamesjustlike < data-api/sql/2026-11-30_add_category_videos.sql
--
-- Один ролик на основную категорию (UNIQUE category_id), товары категории и её подкатегорий
-- используют один и тот же ролик. categories.id = INT, поэтому category_id тоже INT.
-- MEDIUMBLOB вмещает до 16 МиБ (лимит ролика 10 МиБ).
-- Для загрузки в MySQL должно быть: max_allowed_packet >= 16M
--   SET GLOBAL max_allowed_packet = 16777216;   -- или в my.ini: max_allowed_packet=16M

CREATE TABLE IF NOT EXISTS `category_videos` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `category_id` INT          NOT NULL,
  `video_data`  MEDIUMBLOB   NOT NULL,
  `file_name`   VARCHAR(255) NOT NULL,
  `mime_type`   VARCHAR(50)  NOT NULL DEFAULT 'video/mp4',
  `file_size`   INT UNSIGNED NOT NULL,
  `sha256`      CHAR(64)     NOT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  -- одно видео на категорию
  UNIQUE KEY `uq_category_videos_category` (`category_id`),
  CONSTRAINT `fk_category_videos_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_category_videos_mime`
    CHECK (`mime_type` IN ('video/mp4')),
  CONSTRAINT `chk_category_videos_size`
    CHECK (`file_size` BETWEEN 1 AND 10485760)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
