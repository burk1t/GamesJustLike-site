<?php

/**
 * Массовая загрузка изображений товаров в таблицу product_images (BLOB).
 * Запуск ТОЛЬКО из терминала, из каталога data-api:
 *
 *   php tools/import_images.php                       # режим skip (по умолчанию)
 *   php tools/import_images.php --mode=replace        # контролируемая замена
 *   php tools/import_images.php --map=import/one.csv --mode=replace
 *   php tools/import_images.php --dry-run             # только проверка файлов
 *   php tools/import_images.php --verify              # сверка BLOB в БД
 *
 * Файл соответствий (CSV): product_id,filename[,file_size,sha256]
 * Файлы читаются только из data-api/import/images/.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Скрипт запускается только из командной строки.\n");
}

require_once __DIR__ . '/../config/database.php';

const MAX_IMAGE_BYTES = 1048576; // 1 МиБ
const ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp'];

$importRoot = __DIR__ . '/../import';
$imageDir   = realpath($importRoot . '/images');

// ---------- аргументы ----------
$opts = ['mode' => 'skip', 'map' => $importRoot . '/mapping.csv', 'dry-run' => false, 'verify' => false, 'only' => null];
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

// ---------- режим --verify ----------
if ($opts['verify']) {
    exit(verifyBlobs($pdo));
}

// ---------- чтение файла соответствий ----------
if ($imageDir === false) {
    fwrite(STDERR, "Не найдена папка импорта data-api/import/images\n");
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
$productIds = array_flip($pdo->query('SELECT id FROM products')->fetchAll(PDO::FETCH_COLUMN));
$totalProducts = count($productIds);

$errors = [];
$seenIds = [];
$seenFiles = [];
$prepared = [];

foreach ($rows as $line => $row) {
    $pid = filter_var($row['product_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $file = $row['filename'];
    $tag = "строка $line (product_id={$row['product_id']}, файл=$file)";

    if ($pid === false) {
        $errors[] = "$tag: некорректный product_id";
        continue;
    }
    if (!isset($productIds[$pid])) {
        $errors[] = "$tag: товар с таким ID не существует";
        continue;
    }
    if (isset($seenIds[$pid])) {
        $errors[] = "$tag: повторяющийся product_id";
        continue;
    }
    if (isset($seenFiles[$file])) {
        $errors[] = "$tag: файл уже назначен другому товару";
        continue;
    }
    $seenIds[$pid] = true;
    $seenFiles[$file] = true;

    // имя файла без каталогов; чтение только из папки импорта
    if ($file === '' || basename($file) !== $file) {
        $errors[] = "$tag: имя файла не должно содержать путь";
        continue;
    }
    $path = realpath($imageDir . DIRECTORY_SEPARATOR . $file);
    if ($path === false || strpos($path, $imageDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
        $errors[] = "$tag: файл не найден в папке импорта";
        continue;
    }

    $size = filesize($path);
    if ($size === false || $size < 1) {
        $errors[] = "$tag: пустой файл";
        continue;
    }
    if ($size > MAX_IMAGE_BYTES) {
        $errors[] = "$tag: размер $size байт превышает лимит " . MAX_IMAGE_BYTES;
        continue;
    }

    // фактический MIME по содержимому, а не по расширению
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($path);
    if (!in_array($mime, ALLOWED_MIME, true)) {
        $errors[] = "$tag: недопустимый тип содержимого ($mime)";
        continue;
    }
    $info = @getimagesize($path);
    if ($info === false || ($info['mime'] ?? '') !== $mime) {
        $errors[] = "$tag: файл не распознаётся как изображение";
        continue;
    }

    $prepared[$pid] = ['path' => $path, 'file' => $file, 'mime' => $mime, 'row' => $row, 'line' => $line];
}

if ($errors !== []) {
    echo "ОШИБКИ ПРОВЕРКИ — импорт отменён, база не изменена:\n";
    foreach ($errors as $e) {
        echo "  - $e\n";
    }
    writeLog($importRoot, [], $errors);
    exit(1);
}

if ($opts['dry-run']) {
    echo "Проверка пройдена: " . count($prepared) . " файлов готовы к импорту (dry-run, запись не выполнялась).\n";
    exit(0);
}

// ---------- этап 2: запись в одной транзакции ----------
$results = []; // product_id => [status, size, sha256]
$added = $replaced = $skipped = 0;

try {
    $pdo->beginTransaction();

    $find = $pdo->prepare('SELECT sha256 FROM product_images WHERE product_id = :pid');
    $insert = $pdo->prepare(
        'INSERT INTO product_images (product_id, image_data, mime_type, file_size, sha256)
         VALUES (:pid, :data, :mime, :size, :sha)'
    );
    $update = $pdo->prepare(
        'UPDATE product_images
            SET image_data = :data, mime_type = :mime, file_size = :size, sha256 = :sha,
                created_at = CURRENT_TIMESTAMP
          WHERE product_id = :pid'
    );

    foreach ($prepared as $pid => $item) {
        // размер и хеш считаются по тем же байтам, что пишутся в БД
        $bytes = file_get_contents($item['path']);
        if ($bytes === false) {
            throw new RuntimeException("Не удалось прочитать файл {$item['file']}");
        }
        $size = strlen($bytes);
        $sha = hash('sha256', $bytes);

        $row = $item['row'];
        if ($row['file_size'] !== '' && (int)$row['file_size'] !== $size) {
            throw new RuntimeException("Файл {$item['file']}: размер $size не совпадает с таблицей соответствий");
        }
        if ($row['sha256'] !== '' && strcasecmp($row['sha256'], $sha) !== 0) {
            throw new RuntimeException("Файл {$item['file']}: SHA-256 не совпадает с таблицей соответствий");
        }

        $find->execute([':pid' => $pid]);
        $existing = $find->fetchColumn();

        if ($existing === false) {
            $stmt = $insert;
            $status = 'added';
            $added++;
        } elseif (strcasecmp((string)$existing, $sha) === 0) {
            $results[$pid] = ['skipped (совпадает)', $size, $sha];
            $skipped++;
            continue;
        } elseif ($opts['mode'] === 'replace') {
            $stmt = $update;
            $status = 'replaced';
            $replaced++;
        } else {
            $results[$pid] = ['skipped (есть другое, режим skip)', $size, $sha];
            $skipped++;
            continue;
        }

        $stmt->bindValue(':pid', $pid, PDO::PARAM_INT);
        $stmt->bindValue(':data', $bytes, PDO::PARAM_LOB);
        $stmt->bindValue(':mime', $item['mime'], PDO::PARAM_STR);
        $stmt->bindValue(':size', $size, PDO::PARAM_INT);
        $stmt->bindValue(':sha', $sha, PDO::PARAM_STR);
        $stmt->execute();

        $results[$pid] = [$status, $size, $sha];
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "ОШИБКА ИМПОРТА, все изменения отменены: " . $e->getMessage() . "\n";
    writeLog($importRoot, [], [$e->getMessage()]);
    exit(1);
}

// ---------- итоговый отчёт ----------
$withImage = (int)$pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn();
$report = [
    'Товаров в каталоге'           => $totalProducts,
    'Строк в файле соответствий'   => count($rows),
    'Обработано файлов'            => count($prepared),
    'Добавлено'                    => $added,
    'Заменено'                     => $replaced,
    'Пропущено'                    => $skipped,
    'Ошибок'                       => 0,
    'Товаров с изображением в БД'  => $withImage,
    'Товаров без изображения'      => $totalProducts - $withImage,
];
echo "Режим: {$opts['mode']}\n";
foreach ($report as $k => $v) {
    echo str_pad($k . ':', 34) . $v . "\n";
}
$logFile = writeLog($importRoot, $results, [], $report);
echo "Журнал: $logFile\n";
exit(0);

// =====================================================================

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
    if (!in_array('product_id', $header, true) || !in_array('filename', $header, true)) {
        fwrite(STDERR, "В CSV обязательны столбцы product_id и filename\n");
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
            'product_id' => trim((string)$assoc['product_id']),
            'filename'   => trim((string)$assoc['filename']),
            'file_size'  => trim((string)($assoc['file_size'] ?? '')),
            'sha256'     => trim((string)($assoc['sha256'] ?? '')),
        ];
        if ($only !== null && $row['product_id'] !== $only) {
            continue;
        }
        $rows[$line] = $row;
    }
    fclose($fh);
    return $rows;
}

function writeLog(string $root, array $results, array $errors, array $report = []): string
{
    $file = $root . '/import_log_' . date('Ymd_His') . '.txt';
    $out = "Импорт изображений " . date('Y-m-d H:i:s') . "\n";
    foreach ($report as $k => $v) {
        $out .= "$k: $v\n";
    }
    $out .= "\nproduct_id | результат | размер | sha256\n";
    ksort($results);
    foreach ($results as $pid => [$status, $size, $sha]) {
        $out .= "$pid | $status | $size | $sha\n";
    }
    foreach ($errors as $e) {
        $out .= "ОШИБКА: $e\n";
    }
    file_put_contents($file, $out);
    return $file;
}

/** Сверка метаданных с фактическим содержимым BLOB (длина и SHA-256 считаются в SQL). */
function verifyBlobs(PDO $pdo): int
{
    $sql = 'SELECT product_id, mime_type, file_size, sha256,
                   LENGTH(image_data) AS real_size,
                   SHA2(image_data, 256) AS real_sha
              FROM product_images ORDER BY product_id';
    $bad = 0;
    $total = 0;
    echo "product_id | mime | file_size | LENGTH(image_data) | sha256(real) | статус\n";
    foreach ($pdo->query($sql) as $r) {
        $total++;
        $ok = ((int)$r['file_size'] === (int)$r['real_size']) && strcasecmp($r['sha256'], $r['real_sha']) === 0;
        if (!$ok) {
            $bad++;
        }
        echo "{$r['product_id']} | {$r['mime_type']} | {$r['file_size']} | {$r['real_size']} | "
           . substr($r['real_sha'], 0, 16) . "… | " . ($ok ? 'OK' : 'РАСХОЖДЕНИЕ') . "\n";
    }
    echo "Проверено: $total, расхождений: $bad\n";
    return $bad === 0 ? 0 : 1;
}
