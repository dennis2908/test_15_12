<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Import\CsvStreamReader;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\ImportLogger;
use EnrolmentSync\Import\Normalizer;
use EnrolmentSync\Import\PreviewTokenService;
use EnrolmentSync\Import\RowValidator;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Client-Rev');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$storageDir = sys_get_temp_dir() . '/enrolment_sync_uploads';
if (!is_dir($storageDir)) {
    mkdir($storageDir, 0775, true);
}

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $config = DatabaseConfig::fromEnvironment();
    $pdo = ConnectionFactory::create($config);
    $tokenService = new PreviewTokenService($config->appSecret);
    $logger = new ImportLogger(dirname(__DIR__) . '/import.log');
    $engine = new ImportEngine(
        $pdo,
        new CsvStreamReader(),
        new RowValidator(new Normalizer('Pacific/Auckland')),
        $logger
    );

    if ($method === 'GET' && $uriPath === '/api/health') {
        $respond(200, ['status' => 'ok']);
    }

    if ($method === 'POST' && $uriPath === '/api/schema') {
        (new SchemaManager($pdo))->createSchema();
        $respond(200, ['status' => 'schema_created']);
    }

    if ($method === 'GET' && $uriPath === '/api/enrolments') {
        $stmt = $pdo->query(<<<'SQL'
SELECT
    u.email,
    u.display_name,
    c.code AS course_code,
    e.role,
    e.status,
    to_char(e.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS starts_at_utc,
    to_char(e.ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS ends_at_utc,
    to_char(e.source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS source_updated_at_utc
FROM enrolments e
JOIN users u ON e.user_id = u.id
JOIN courses c ON e.course_id = c.id
ORDER BY u.email ASC, c.code ASC
LIMIT 500
SQL
        );
        $respond(200, ['enrolments' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $uriPath === '/api/preview') {
        if (!isset($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $respond(400, ['error' => 'Missing or failed CSV file upload under field "file".']);
        }

        $uploadId = bin2hex(random_bytes(16));
        $destPath = $storageDir . '/' . $uploadId . '.csv';
        if (!move_uploaded_file((string) $_FILES['file']['tmp_name'], $destPath)) {
            $respond(500, ['error' => 'Failed to persist uploaded file.']);
        }

        $result = $engine->run(
            filePath: $destPath,
            dryRun: true,
            collectDetailed: true,
            maxDetailedRows: 50000
        );

        $token = $tokenService->issueToken($destPath);

        $respond(200, [
            'upload_id' => $uploadId,
            'preview_token' => $token,
            'total_rows' => $result->totalRows,
            'counts' => $result->counts,
            'rows' => $result->previewRows,
            'rejects' => $result->rejectRows,
            'truncated' => $result->truncatedPreview,
        ]);
    }

    if ($method === 'POST' && $uriPath === '/api/apply') {
        $rawBody = file_get_contents('php://input') ?: '';
        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            $respond(400, ['error' => 'Invalid JSON request body.']);
        }

        $uploadId = (string) ($body['upload_id'] ?? '');
        $token = (string) ($body['preview_token'] ?? '');

        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            $respond(400, ['error' => 'Invalid upload_id.']);
        }

        $filePath = $storageDir . '/' . $uploadId . '.csv';
        if (!is_file($filePath)) {
            $respond(404, ['error' => 'Uploaded file not found or expired. Run preview again.']);
        }

        if ($token === '' || !$tokenService->verifyToken($token, $filePath)) {
            $respond(403, ['error' => 'Invalid or missing preview_token for this file. Preview must run before apply.']);
        }

        $result = $engine->run(
            filePath: $filePath,
            dryRun: false,
            collectDetailed: true,
            maxDetailedRows: 50000
        );

        @unlink($filePath);

        $respond(200, [
            'status' => 'applied',
            'total_rows' => $result->totalRows,
            'counts' => $result->counts,
            'deleted_stale_enrolments' => $result->deletedStaleEnrolments,
            'rejects' => $result->rejectRows,
        ]);
    }

    $respond(404, ['error' => 'Endpoint not found.']);
} catch (RuntimeException $e) {
    $status = str_contains($e->getMessage(), 'in progress') ? 409 : 422;
    $respond($status, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    $respond(500, ['error' => 'Internal server error: ' . $e->getMessage()]);
}
