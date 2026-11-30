<?php

/**
 * Загрузка видеороликов основных категорий в таблицу category_videos (BLOB).
 * Запуск ТОЛЬКО из терминала, из каталога data-api:
 *
 *   php tools/import_videos.php                      # режим skip (по умолчанию)
 *   php tools/import_videos.php --mode=replace       # заменить ролик, если файл изменился
 *   php tools/import_videos.php --map=import/mapping_videos.csv --only=3 --mode=replace
 *   php tools/import_videos.php --dry-run            # только проверка файлов
 *   php tools/import_videos.php --verify             # сверка BLOB в БД
 *
 * Файл соответствий (CSV): category_id,filename
 * Файлы читаются только из data-api/import/videos/.
 * Повторный запуск не создаёт дубликатов: на категорию приходится ровно одна запись.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Скрипт запускается только из командной строки.\n");
}

require_once __DIR__ . '/../config/database.php';

const MAX_VIDEO_BYTES = 10485760; // 10 МиБ
const MAX_VIDEO_SECONDS = 60;
const ALLOWED_MIME = ['video/mp4'];

$importRoot = __DIR__ . '/../import';
$videoDir   = realpath($importRoot . '/videos');

// ---------- аргументы ----------
$opts = ['mode' => 'skip', 'map' => $importRoot . '/mapping_videos.csv', 'dry-run' => false, 'verify' => false, 'only' => null];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $opts['dry-run'] = true;
    } elseif ($arg === '--verify') {
        $opts['verify'] = true;
    } elseif (preg_match('/^--(mode|map|only)=(.+)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, "Неизвестный аргумент: $arg\n");
        exit(2);
    }
}
if (!in_array($opts['mode'], ['skip', 'replace'], true)) {
    fwrite(STDERR, "--mode должен быть skip или replace\n");
    exit(2);
}

try {
    $pdo = getDatabaseConnection();
} catch (Throwable $e) {
    fwrite(STDERR, "Нет подключения к базе данных.\n");
    exit(1);
}

if ($opts['verify']) {
    exit(verifyBlobs($pdo));
}

if ($videoDir === false) {
    fwrite(STDERR, "Не найдена папка импорта data-api/import/videos\n");
    exit(1);
}
$mapPath = realpath($opts['map']);
$importReal = realpath($importRoot);
if ($mapPath === false || strpos($mapPath, $importReal . DIRECTORY_SEPARATOR) !== 0) {
    fwrite(STDERR, "Файл соответствий должен находиться в data-api/import/\n");
    exit(1);
}

$rows = readMapping($mapPath, $opts['only']);
if ($rows === []) {
    fwrite(STDERR, "Файл соответствий пуст.\n");
    exit(1);
}

// ---------- этап 1: проверка всех строк (ничего не пишем) ----------
$categoryIds = array_flip($pdo->query('SELECT id FROM categories')->fetchAll(PDO::FETCH_COLUMN));
$totalCategories = count($categoryIds);

$errors = [];
$seenIds = [];
$prepared = [];
$finfo = new finfo(FILEINFO_MIME_TYPE);

foreach ($rows as $line => $row) {
    $cid = filter_var($row['category_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $file = $row['filename'];
    $tag = "строка $line (category_id={$row['category_id']}, файл=$file)";

    if ($cid === false) {
        $errors[] = "$tag: некорректный category_id";
        continue;
    }
    if (!isset($categoryIds[$cid])) {
        $errors[] = "$tag: категории с таким ID не существует";
        continue;
    }
    if (isset($seenIds[$cid])) {
        $errors[] = "$tag: повторяющийся category_id";
        continue;
    }
    $seenIds[$cid] = true;

    if ($file === '' || basename($file) !== $file) {
        $errors[] = "$tag: имя файла не должно содержать путь";
        continue;
    }
    $path = realpath($videoDir . DIRECTORY_SEPARATOR . $file);
    if ($path === false || strpos($path, $videoDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
        $errors[] = "$tag: файл не найден в папке импорта";
        continue;
    }
    if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'mp4') {
        $errors[] = "$tag: допустимо только расширение .mp4";
        continue;
    }

    $size = filesize($path);
    if ($size === false || $size < 1) {
        $errors[] = "$tag: пустой файл";
        continue;
    }
    if ($size > MAX_VIDEO_BYTES) {
        $errors[] = "$tag: размер $size байт превышает лимит " . MAX_VIDEO_BYTES;
        continue;
    }

    // фактический тип по содержимому: MP4-контейнер начинается с блока ftyp
    $mime = $finfo->file($path);
    $head = file_get_contents($path, false, null, 0, 12);
    if (!in_array($mime, ALLOWED_MIME, true) || $head === false || substr($head, 4, 4) !== 'ftyp') {
        $errors[] = "$tag: файл не является MP4 (определён тип $mime)";
        continue;
    }

    // длительность проверяется, если в системе есть ffprobe
    $duration = probeDuration($path);
    if ($duration !== null && $duration > MAX_VIDEO_SECONDS + 0.5) {
        $errors[] = sprintf('%s: длительность %.1f с больше %d с', $tag, $duration, MAX_VIDEO_SECONDS);
        continue;
    }

    $prepared[$cid] = ['path' => $path, 'file' => $file, 'mime' => $mime, 'row' => $row, 'duration' => $duration];
}

if ($errors !== []) {
    echo "ОШИБКИ ПРОВЕРКИ — импорт отменён, база не изменена:\n";
    foreach ($errors as $e) {
        echo "  - $e\n";
    }
    exit(1);
}

if ($opts['dry-run']) {
    echo "Проверка пройдена: " . count($prepared) . " файлов готовы к импорту (dry-run, запись не выполнялась).\n";
    exit(0);
}

// ---------- этап 2: запись в одной транзакции ----------
$results = [];
$added = $replaced = $skipped = 0;

try {
    $pdo->beginTransaction();

    $find = $pdo->prepare('SELECT sha256 FROM category_videos WHERE category_id = :cid');
    $insert = $pdo->prepare(
        'INSERT INTO category_videos (category_id, video_data, file_name, mime_type, file_size, sha256)
         VALUES (:cid, :data, :name, :mime, :size, :sha)'
    );
    $update = $pdo->prepare(
        'UPDATE category_videos
            SET video_data = :data, file_name = :name, mime_type = :mime, file_size = :size,
                sha256 = :sha, created_at = CURRENT_TIMESTAMP
          WHERE category_id = :cid'
    );

    foreach ($prepared as $cid => $item) {
        // размер и хеш считаются по тем же байтам, что пишутся в БД
        $bytes = file_get_contents($item['path']);
        if ($bytes === false) {
            throw new RuntimeException("Не удалось прочитать файл {$item['file']}");
        }
        $size = strlen($bytes);
        $sha = hash('sha256', $bytes);

        $find->execute([':cid' => $cid]);
        $existing = $find->fetchColumn();

        if ($existing === false) {
            $stmt = $insert;
            $status = 'added';
            $added++;
        } elseif (strcasecmp((string)$existing, $sha) === 0) {
            $results[$cid] = ['skipped (совпадает)', $size];
            $skipped++;
            continue;
        } elseif ($opts['mode'] === 'replace') {
            $stmt = $update;
            $status = 'replaced';
            $replaced++;
        } else {
            $results[$cid] = ['skipped (есть другое, режим skip)', $size];
            $skipped++;
            continue;
        }

        $stmt->bindValue(':cid', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':data', $bytes, PDO::PARAM_LOB);
        $stmt->bindValue(':name', $item['file'], PDO::PARAM_STR);
        $stmt->bindValue(':mime', $item['mime'], PDO::PARAM_STR);
        $stmt->bindValue(':size', $size, PDO::PARAM_INT);
        $stmt->bindValue(':sha', $sha, PDO::PARAM_STR);
        $stmt->execute();

        $results[$cid] = [$status, $size];
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "ОШИБКА ИМПОРТА, все изменения отменены: " . $e->getMessage() . "\n";
    exit(1);
}

// ---------- итоговый отчёт ----------
ksort($results);
foreach ($results as $cid => [$status, $size]) {
    echo str_pad("category_id=$cid", 16) . str_pad($status, 36) . "$size байт\n";
}
$withVideo = (int)$pdo->query('SELECT COUNT(*) FROM category_videos')->fetchColumn();
echo "\nКатегорий в каталоге:        $totalCategories\n";
echo "Добавлено / заменено / пропущено: $added / $replaced / $skipped\n";
echo "Категорий с видео в БД:      $withVideo\n";
echo "Категорий без видео:         " . ($totalCategories - $withVideo) . "\n";
exit(0);

// =====================================================================

function probeDuration(string $path): ?float
{
    if (!function_exists('shell_exec')) {
        return null;
    }
    $out = @shell_exec('ffprobe -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($path) . ' 2>&1');
    if ($out === null || !is_numeric(trim($out))) {
        return null; // ffprobe не установлен — длительность проверяется вручную в браузере
    }
    return (float)trim($out);
}

function readMapping(string $path, ?string $only): array
{
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return [];
    }
    $header = fgetcsv($fh, 0, ',', '"', '');
    if ($header === false) {
        return [];
    }
    $header[0] = ltrim((string)$header[0], "\xEF\xBB\xBF");
    $header = array_map('trim', $header);
    if (!in_array('category_id', $header, true) || !in_array('filename', $header, true)) {
        fwrite(STDERR, "В CSV обязательны столбцы category_id и filename\n");
        exit(1);
    }

    $rows = [];
    $line = 1;
    while (($cols = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $line++;
        if ($cols === [null] || count($cols) < 2) {
            continue;
        }
        $assoc = array_combine($header, array_pad($cols, count($header), ''));
        $row = [
            'category_id' => trim((string)$assoc['category_id']),
            'filename'    => trim((string)$assoc['filename']),
        ];
        if ($only !== null && $row['category_id'] !== $only) {
            continue;
        }
        $rows[$line] = $row;
    }
    fclose($fh);
    return $rows;
}

/** Сверка метаданных с фактическим содержимым BLOB (длина и SHA-256 считаются в SQL). */
function verifyBlobs(PDO $pdo): int
{
    $rows = $pdo->query(
        'SELECT category_id, file_name, file_size, sha256,
                LENGTH(video_data) AS real_size, SHA2(video_data, 256) AS real_sha
           FROM category_videos ORDER BY category_id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $bad = 0;
    foreach ($rows as $r) {
        $ok = (int)$r['file_size'] === (int)$r['real_size'] && strcasecmp($r['sha256'], $r['real_sha']) === 0 && (int)$r['real_size'] > 0;
        echo str_pad('category_id=' . $r['category_id'], 16) . str_pad($r['file_name'], 12)
            . str_pad($r['real_size'] . ' байт', 16) . ($ok ? 'OK' : 'РАСХОЖДЕНИЕ') . "\n";
        if (!$ok) {
            $bad++;
        }
    }
    $cats = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
    echo "\nКатегорий: $cats, записей с видео: " . count($rows) . ", расхождений: $bad\n";
    return ($bad === 0 && count($rows) === $cats) ? 0 : 1;
}
