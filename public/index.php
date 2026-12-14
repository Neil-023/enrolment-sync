<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\ConnectionFactory;
use App\Config\DatabaseConfig;
use App\Http\HttpRequest;
use App\Http\ImportController;
use App\Import\CsvRowParser;
use App\Import\ImportEngine;
use App\Import\ImportQueryService;
use App\Import\RowNormalizer;
use App\Import\RowValidator;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $config = DatabaseConfig::fromEnvironment(getenv());
    $pdo = (new ConnectionFactory())->create($config);
} catch (Throwable) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Failed to connect to database.'], JSON_THROW_ON_ERROR);
    exit;
}

$uploadedFile = null;
if (isset($_FILES['file']) && is_array($_FILES['file'])) {
    $uploadedFile = [
        'name' => (string) ($_FILES['file']['name'] ?? 'upload.csv'),
        'tmp_name' => (string) ($_FILES['file']['tmp_name'] ?? ''),
        'error' => (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE),
    ];
}

/** @var array<string, string> $query */
$query = [];
foreach ($_GET as $k => $v) {
    if (is_string($k) && is_scalar($v)) {
        $query[$k] = (string) $v;
    }
}

$request = new HttpRequest(
    method: $method,
    path: $path,
    query: $query,
    rawBody: $method === 'POST' ? (string) file_get_contents('php://input') : '',
    uploadedFile: $uploadedFile,
);

$engine = new ImportEngine(
    pdo: $pdo,
    parser: new CsvRowParser(),
    validator: new RowValidator(new RowNormalizer()),
);

$controller = new ImportController(
    engine: $engine,
    queryService: new ImportQueryService($pdo),
);

$response = $controller->handle($request);

http_response_code($response->statusCode);
foreach ($response->headers as $name => $value) {
    header(sprintf('%s: %s', $name, $value));
}

if ($response->streamWriter !== null) {
    $out = fopen('php://output', 'wb');
    if (is_resource($out)) {
        ($response->streamWriter)($out);
        fclose($out);
    }
    exit;
}

echo $response->body;
