<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use EnrolmentSync\Import\CsvStreamReader;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\ImportLogger;
use EnrolmentSync\Import\Normalizer;
use EnrolmentSync\Import\RowValidator;

// Load optional .env if present

$envPath = dirname(__DIR__) . '/.env';
if (is_file($envPath) && is_readable($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $trimmed, 2);
        $name = trim($name);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if (getenv($name) === false) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}

// CORS headers for Vite / local dev if needed
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
header('Access-Control-Allow-Origin: ' . ($origin !== '' ? $origin : '*'));
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Convert PHP warnings/notices into exceptions so JSON responses stay clean
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $e): void {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'error' => $e->getMessage(),
        'type' => basename(str_replace('\\', '/', $e::class)),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
});

function jsonResponse(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function createPdoConnection(): PDO
{
    $dsn = getenv('DB_DSN') ?: '';
    if ($dsn === '') {
        $host = getenv('DB_HOST') ?: 'db';
        $port = getenv('DB_PORT') ?: '5432';
        $dbName = getenv('DB_NAME') ?: 'sync';
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbName}";
    }

    $user = getenv('DB_USER') ?: 'sync';
    $password = getenv('DB_PASS') ?: getenv('DB_PASSWORD') ?: 'sync';

    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function resolveUploadedCsvPath(): string
{
    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        jsonResponse(400, ['error' => 'Missing uploaded CSV file under field name "file".']);
    }

    $file = $_FILES['file'];
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($uploadError !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'Uploaded file exceeds PHP upload_max_filesize.',
            UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds HTML MAX_FILE_SIZE.',
            UPLOAD_ERR_PARTIAL => 'Uploaded file was only partially received.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload folder on server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write uploaded file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.',
        ];
        jsonResponse(400, [
            'error' => $messages[$uploadError] ?? "File upload failed with error code {$uploadError}.",
        ]);
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        jsonResponse(400, ['error' => 'Invalid uploaded temporary file.']);
    }

    return $tmpName;
}

function readField(mixed $source, array $keys, string $default = ''): string
{
    if (is_array($source)) {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null && $source[$key] !== '') {
                return is_scalar($source[$key]) ? (string) $source[$key] : $default;
            }
        }
        return $default;
    }

    if (is_object($source)) {
        $ref = new \ReflectionObject($source);
        foreach ($keys as $key) {
            if (!$ref->hasProperty($key)) {
                continue;
            }
            $prop = $ref->getProperty($key);
            $val = $prop->getValue($source);
            if ($val !== null && $val !== '' && is_scalar($val)) {
                return (string) $val;
            }
        }
    }

    return $default;
}

function readSubSource(mixed $source, array $keys): mixed
{
    if (is_array($source)) {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null) {
                return $source[$key];
            }
        }
        return null;
    }

    if (is_object($source)) {
        $ref = new \ReflectionObject($source);
        foreach ($keys as $key) {
            if (!$ref->hasProperty($key)) {
                continue;
            }
            $val = $ref->getProperty($key)->getValue($source);
            if ($val !== null) {
                return $val;
            }
        }
    }

    return null;
}


function normalizePreviewRow(mixed $row): array
{
    $record = readSubSource($row, ['record', 'enrolmentRecord', 'enrolment_record']);
    $raw = readSubSource($row, ['rawRow', 'raw_row', 'raw', 'data']);
    if (!is_array($raw) && !is_object($raw)) {
        $raw = [];
    }

    $line = (int) readField($row, ['line', 'lineNumber', 'line_number'], '0');

    $actionObj = readSubSource($row, ['action']);
    $rawAction = is_object($actionObj) && property_exists($actionObj, 'value')
        ? (string) $actionObj->value
        : readField($row, ['action'], 'skip');

    $reasonObj = readSubSource($row, ['reason']);
    $rawReason = is_object($reasonObj) && property_exists($reasonObj, 'value')
        ? (string) $reasonObj->value
        : readField($row, ['reason'], '');

    $detail = readField($row, ['detail', 'diff', 'message'], '');

    $email = readField($record, ['email', 'userEmail', 'user_email'], '')
        ?: readField($raw, ['email', 'user_email'], '')
        ?: readField($row, ['email'], '');

    $name = readField($record, ['displayName', 'display_name', 'fullName', 'full_name', 'name'], '');
    if ($name === '') {
        $first = readField($record, ['firstName', 'first_name'], '')
            ?: readField($raw, ['first_name', 'firstName'], '');
        $last = readField($record, ['lastName', 'last_name'], '')
            ?: readField($raw, ['last_name', 'lastName'], '');
        $name = trim($first . ' ' . $last);
    }
    if ($name === '') {
        $name = readField($row, ['name', 'displayName', 'display_name'], '');
    }

    $course = readField($record, ['courseCode', 'course_code', 'course'], '')
        ?: readField($raw, ['course_code', 'courseCode', 'course'], '')
        ?: readField($row, ['course', 'courseCode', 'course_code'], '');

    $role = readField($record, ['role', 'enrolmentRole', 'enrolment_role'], '')
        ?: readField($raw, ['role'], '')
        ?: readField($row, ['role'], '');

    return [
        'line' => $line,
        'action' => strtolower($rawAction),
        'reason' => $rawReason,
        'email' => $email,
        'name' => $name,
        'course' => $course,
        'role' => $role,
        'detail' => $detail,
    ];
}

function buildImportEngine(PDO $pdo): ImportEngine
{
    $reader = new CsvStreamReader();
    $normalizer = new Normalizer();
    $validator = new RowValidator($normalizer);

    return new ImportEngine(
        $pdo,
        $reader,
        $validator,
        null
    );
}


function formatImportPayload(object $result, bool $applied, ?string $message = null): array
{
    $counts = is_array($result->counts ?? null) ? $result->counts : ($result->summary ?? []);
    $rawRows = $result->rows ?? $result->previewRows ?? [];
    $rawRejects = $result->rejects ?? $result->rejectRows ?? [];

    $allRows = array_map('normalizePreviewRow', is_array($rawRows) ? $rawRows : []);
    $rejectRows = array_map('normalizePreviewRow', is_array($rawRejects) ? $rawRejects : []);

    $page = max(1, (int) ($_GET['page'] ?? $_POST['page'] ?? 1));
    $perPage = min(500, max(1, (int) ($_GET['per_page'] ?? $_POST['per_page'] ?? 5000)));
    $totalRows = count($allRows);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $safePage = min($page, $totalPages);
    $offset = ($safePage - 1) * $perPage;
    $pagedRows = array_slice($allRows, $offset, $perPage);

    $payload = [
        'summary' => [
            'all' => (int) ($counts['all'] ?? $counts['total'] ?? $result->totalRows ?? $totalRows),
            'create' => (int) ($counts['create'] ?? 0),
            'update' => (int) ($counts['update'] ?? 0),
            'unchanged' => (int) ($counts['unchanged'] ?? 0),
            'skip' => (int) ($counts['skip'] ?? 0),
            'conflict' => (int) ($counts['conflict'] ?? 0),
        ],
        'rows' => $pagedRows,
        'rejects' => $rejectRows,
        'pagination' => [
            'page' => $safePage,
            'perPage' => $perPage,
            'total' => $totalRows,
            'totalPages' => $totalPages,
        ],
        'applied' => $applied,
    ];

    if ($message !== null) {
        $payload['message'] = $message;
    }

    return $payload;
}

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Strip optional base prefix if mounted under a subfolder
$path = '/' . ltrim($path, '/');

if ($method === 'GET' && ($path === '/api/health' || $path === '/health')) {
    $pdo = createPdoConnection();
    $pdo->query('SELECT 1');
    jsonResponse(200, ['status' => 'ok', 'db' => 'connected']);
}

if ($method === 'POST' && $path === '/api/preview') {
    $csvPath = resolveUploadedCsvPath();
    $pdo = createPdoConnection();
    $engine = buildImportEngine($pdo);

    $result = $engine->run(
        filePath: $csvPath,
        dryRun: true,
        collectDetailed: true,
        maxDetailedRows: 200000,
    );
    jsonResponse(200, formatImportPayload($result, applied: false));
}

if ($method === 'POST' && $path === '/api/apply') {
    $csvPath = resolveUploadedCsvPath();
    $pdo = createPdoConnection();
    $engine = buildImportEngine($pdo);

    $result = $engine->run(
        filePath: $csvPath,
        dryRun: false,
        collectDetailed: true,
        maxDetailedRows: 200000,
    );
    $counts = is_array($result->counts ?? null) ? $result->counts : ($result->summary ?? []);
    $created = (int) ($counts['create'] ?? 0);
    $updated = (int) ($counts['update'] ?? 0);

    jsonResponse(200, formatImportPayload(
        $result,
        applied: true,
        message: "Import applied: {$created} created, {$updated} updated."
    ));
}

jsonResponse(404, [
    'error' => 'Not found',
    'method' => $method,
    'path' => $path,
]);