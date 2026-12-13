<?php
// Приём заявки с лендинга: запись в файл и отправка в группу MAX.
// Настройки (токен бота и chat_id) лежат в .env в корне проекта, вне веб-корня.
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function clean(string $value, int $max): string
{
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return mb_substr($value, 0, $max);
}

// Защита от формул при открытии CSV в Excel
function csvSafe(string $value): string
{
    if (preg_match('/^\+[\d\s()-]+$/', $value)) {
        return $value; // обычный телефон с плюсом
    }
    return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
}

function logError(string $dir, string $message): void
{
    @file_put_contents($dir . '/errors.log', date('c') . ' ' . $message . "\n", FILE_APPEND | LOCK_EX);
}

// Домен, с которого пришла заявка. Берётся из запроса, чтобы не зависеть от формы;
// LEAD_SOURCE в .env позволяет задать значение вручную (например, на тестовом домене).
function leadSource(string $configured = ''): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $value = trim($configured) !== '' ? trim($configured) : $host;
    $value = strtolower($value);
    $value = preg_replace('~^https?://~', '', $value) ?? '';
    $value = preg_replace('~^www\.~', '', $value) ?? '';
    $value = preg_replace('~[:/?#].*$~', '', $value) ?? '';
    $value = preg_replace('/[^a-z0-9.-]+/', '', $value) ?? '';
    $value = trim($value, '.');
    if ($value === '') {
        $value = 'eda-v-tochku.ru';
    }
    return mb_substr($value, 0, 100);
}

function leadsCsvHeader(string $csv): array
{
    if (!is_file($csv)) {
        return [];
    }
    $fh = @fopen($csv, 'rb');
    if (!$fh) {
        return [];
    }
    $line = fgets($fh);
    fclose($fh);
    if ($line === false) {
        return [];
    }
    $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? '';
    return str_getcsv(rtrim($line, "\r\n"), ';');
}

// Один раз добавляет колонку в существующий leads.csv, чтобы заголовок и строки не разъехались.
function upgradeLeadsCsv(string $csv, array $oldHeaders, array $newHeader): bool
{
    if (!is_file($csv)) {
        return true;
    }
    $header = leadsCsvHeader($csv);
    if ($header === $newHeader) {
        return true;
    }
    if (!in_array($header, $oldHeaders, true)) {
        return false;
    }
    $raw = @file_get_contents($csv);
    if ($raw === false) {
        return false;
    }
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? '';
    $lines = preg_split('/\r\n|\n|\r/', trim($raw));
    if (!$lines) {
        return false;
    }
    $tmp = $csv . '.tmp' . getmypid();
    $out = @fopen($tmp, 'wb');
    if (!$out) {
        return false;
    }
    $ok = fwrite($out, "\xEF\xBB\xBF") !== false;
    $ok = $ok && fputcsv($out, $newHeader, ';') !== false;
    for ($i = 1, $count = count($lines); $ok && $i < $count; $i++) {
        if (trim($lines[$i]) === '') {
            continue;
        }
        $row = str_getcsv($lines[$i], ';');
        $row = array_slice(array_pad($row, count($newHeader), ''), 0, count($newHeader));
        $ok = fputcsv($out, $row, ';') !== false;
    }
    fclose($out);
    if (!$ok || !@rename($tmp, $csv)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

// Настройки читаются из .env в корне проекта (рядом с public_html, вне веб-корня)
function loadEnv(string $file): array
{
    $env = [];
    if (!is_file($file)) {
        return $env;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        $env[trim($key)] = $value;
    }
    return $env;
}

$env = loadEnv(getenv('ENV_FILE') ?: dirname(__DIR__) . '/.env');
$setting = static fn(string $key, string $default = ''): string => (string)($env[$key] ?? (getenv($key) ?: $default));

$dataDir = $setting('LEADS_DIR', dirname(__DIR__) . '/.leads');
if (!is_dir($dataDir) && !@mkdir($dataDir, 0750, true) && !is_dir($dataDir)) {
    reply(500, ['ok' => false, 'error' => 'storage_unavailable']);
}

// Ловушка для ботов: поле скрыто от людей. Делаем вид, что всё хорошо.
// website — старое имя поля, оставлено для страниц, открытых до обновления.
if (clean((string)($_POST['fax'] ?? $_POST['website'] ?? ''), 200) !== '') {
    reply(200, ['ok' => true]);
}

$name      = clean((string)($_POST['name'] ?? $_POST['company'] ?? ''), 150);
$phone     = clean((string)($_POST['phone'] ?? ''), 30);
$employees = clean((string)($_POST['employees'] ?? ''), 10);
$consent   = ($_POST['consent'] ?? '') !== '';

$digits = preg_replace('/\D+/', '', $phone) ?? '';
$errors = [];
if ($name === '') {
    $errors['name'] = 'Укажите имя';
}
if (strlen($digits) < 10 || strlen($digits) > 15) {
    $errors['phone'] = 'Укажите телефон';
}
if ($employees !== '' && !ctype_digit($employees)) {
    $errors['employees'] = 'Только число';
}
if (!$consent) {
    $errors['consent'] = 'Нужно согласие на обработку данных';
}
if ($errors) {
    reply(422, ['ok' => false, 'errors' => $errors]);
}

// Простое ограничение частоты: не чаще 5 заявок в 10 минут с одного IP
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$rateFile = $dataDir . '/rate.json';
$now = time();
$rate = [];
if (is_file($rateFile)) {
    $rate = json_decode((string)file_get_contents($rateFile), true) ?: [];
}
$hash = hash('sha256', $ip);
$recent = array_values(array_filter($rate[$hash] ?? [], static fn($t) => $t > $now - 600));
if (count($recent) >= 5) {
    reply(429, ['ok' => false, 'error' => 'too_many_requests']);
}
$recent[] = $now;
$rate[$hash] = $recent;
foreach ($rate as $k => $times) {
    if (!array_filter($times, static fn($t) => $t > $now - 600)) {
        unset($rate[$k]);
    }
}
@file_put_contents($rateFile, json_encode($rate), LOCK_EX);

$created = date('Y-m-d H:i:s');
$source = leadSource($setting('LEAD_SOURCE'));
$saved = false;

// 1. Запись в файл leads.csv (UTF-8 с BOM, разделитель «;» — открывается в Excel)
$csv = $dataDir . '/leads.csv';
$oldHeaders = [
    ['Дата', 'Компания', 'Телефон', 'Сотрудников'],
    ['Дата', 'Компания', 'Телефон', 'Сотрудников', 'Сайт'],
];
$newHeader = ['Дата', 'Имя', 'Телефон', 'Сотрудников', 'Сайт'];

// Обновление старого файла и запись строки идут под одним замком,
// иначе заголовок и строки могут разъехаться.
$lock = @fopen($dataDir . '/leads.lock', 'c');
$locked = $lock !== false && flock($lock, LOCK_EX);
$upgraded = true;
if ($locked) {
    $upgraded = upgradeLeadsCsv($csv, $oldHeaders, $newHeader);
}
$header = leadsCsvHeader($csv);
$needsHeader = !$header;
if ($needsHeader) {
    $header = $newHeader;
}
// Значения по названиям колонок: строка подходит и к старому файлу, и к новому.
$values = [
    'Дата' => $created,
    'Имя' => csvSafe($name),
    'Компания' => csvSafe($name),
    'Телефон' => csvSafe($phone),
    'Сотрудников' => $employees,
    'Сайт' => csvSafe($source),
];
$row = [];
foreach ($header as $column) {
    $row[] = array_key_exists($column, $values) ? $values[$column] : '';
}
$fh = @fopen($csv, 'ab');
if ($fh && flock($fh, LOCK_EX)) {
    if ($needsHeader) {
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $header, ';');
    }
    $saved = fputcsv($fh, $row, ';') !== false;
    fflush($fh);
    flock($fh, LOCK_UN);
}
if ($fh) {
    fclose($fh);
}
if ($locked) {
    flock($lock, LOCK_UN);
    fclose($lock);
}
if (!$saved) {
    logError($dataDir, 'cannot write leads.csv');
}
if (!$upgraded) {
    logError($dataDir, 'leads.csv header is unknown, source column was not added');
}

// 2. Отправка в группу MAX (обычным текстом, без разметки)
$sent = false;
$token  = $setting('MAX_BOT_TOKEN');
$chatId = $setting('MAX_CHAT_ID');
if ($token !== '' && $chatId !== '' && function_exists('curl_init')) {
    $base = rtrim($setting('MAX_API_BASE', 'https://platform-api2.max.ru'), '/');
    $text = "Новая заявка с сайта\n"
        . "Сайт: {$source}\n"
        . "Имя: {$name}\n"
        . "Телефон: {$phone}\n";
    if ($employees !== '') {
        $text .= "Сотрудников: {$employees}\n";
    }
    $text .= "Время: {$created}";
    $ch = curl_init($base . '/messages?chat_id=' . rawurlencode($chatId));
    $opts = [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Authorization: ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode(['text' => $text], JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
    ];
    if ($setting('MAX_CA_BUNDLE') !== '') {
        $opts[CURLOPT_CAINFO] = $setting('MAX_CA_BUNDLE');
    }
    curl_setopt_array($ch, $opts);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $sent = $response !== false && $status === 200;
    if (!$sent) {
        logError($dataDir, 'max send failed: http ' . $status . ' ' . curl_error($ch) . ' ' . substr((string)$response, 0, 300));
    }
    curl_close($ch);
} else {
    logError($dataDir, 'max is not configured');
}

if (!$saved && !$sent) {
    reply(500, ['ok' => false, 'error' => 'not_delivered']);
}
reply(200, ['ok' => true]);
