<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * Endpoint:
 * GET /api/incidents/list.php
 *
 * Optional query parameters:
 * ?status=reported
 * ?type=Flood
 * ?limit=100
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): never {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function loadDatabaseHelper(): void
{
    $candidates = [
        dirname(__DIR__, 3) . '/src/db_connection.php',
        dirname(__DIR__, 2) . '/src/db_connection.php',
        __DIR__ . '/../../src/db_connection.php',
        __DIR__ . '/../../../src/db_connection.php',
    ];

    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            require_once $path;
            break;
        }
    }

    if (function_exists('getDatabaseConnection')) {
        return;
    }

    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        eval('function getDatabaseConnection(): PDO { return $GLOBALS["pdo"]; }');
        return;
    }

    if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof PDO) {
        eval('function getDatabaseConnection(): PDO { return $GLOBALS["conn"]; }');
        return;
    }

    eval('
    function getDatabaseConnection(): PDO {
        static $pdo = null;
        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $databaseUrl = getenv("DATABASE_URL") ?: ($_ENV["DATABASE_URL"] ?? "");
        if ($databaseUrl !== "") {
            $parts = parse_url($databaseUrl);
            if ($parts === false || empty($parts["host"])) {
                throw new RuntimeException("Invalid DATABASE_URL configuration.");
            }
            $host = $parts["host"];
            $port = (int) ($parts["port"] ?? 5432);
            $dbname = isset($parts["path"]) ? ltrim($parts["path"], "/") : "postgres";
            $user = isset($parts["user"]) ? urldecode($parts["user"]) : "";
            $pass = isset($parts["pass"]) ? urldecode($parts["pass"]) : "";
            $query = [];
            if (!empty($parts["query"])) {
                parse_str($parts["query"], $query);
            }
            $sslmode = $query["sslmode"] ?? "require";
            $dsn = sprintf("pgsql:host=%s;port=%d;dbname=%s;sslmode=%s", $host, $port, $dbname, $sslmode);
        } else {
            $host = getenv("DB_HOST") ?: ($_ENV["DB_HOST"] ?? "127.0.0.1");
            $port = (int) (getenv("DB_PORT") ?: ($_ENV["DB_PORT"] ?? 5432));
            $dbname = getenv("DB_NAME") ?: ($_ENV["DB_NAME"] ?? "postgres");
            $user = getenv("DB_USER") ?: ($_ENV["DB_USER"] ?? "postgres");
            $pass = getenv("DB_PASS") ?: ($_ENV["DB_PASS"] ?? "");
            $sslmode = getenv("DB_SSLMODE") ?: ($_ENV["DB_SSLMODE"] ?? "prefer");
            $dsn = sprintf("pgsql:host=%s;port=%d;dbname=%s;sslmode=%s", $host, $port, $dbname, $sslmode);
        }

        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return $pdo;
    }
    ');
}

function detectIncidentTimestampColumn(PDO $pdo): ?string
{
    $stmt = $pdo->prepare("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'emergency_incidents'
          AND column_name IN ('reported_at', 'created_at', 'submitted_at', 'timestamp')
    ");
    $stmt->execute();
    $found = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $foundSet = array_flip(array_map('strval', $found ?: []));

    foreach (['reported_at', 'created_at', 'submitted_at', 'timestamp'] as $col) {
        if (isset($foundSet[$col])) {
            return $col;
        }
    }

    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve incidents.'
    ]);
}

try {
    loadDatabaseHelper();
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    $tsColumn = detectIncidentTimestampColumn($pdo);
    $tsSelect = $tsColumn !== null
        ? "{$tsColumn} AS reported_at"
        : 'NULL AS reported_at';
    $orderBy = $tsColumn !== null
        ? "ORDER BY {$tsColumn} DESC NULLS LAST, incident_id DESC"
        : 'ORDER BY incident_id DESC';

    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            {$tsSelect}
        FROM public.emergency_incidents
        WHERE 1 = 1
    ";

    $params = [];

    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= "
        {$orderBy}
        LIMIT {$limit}
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($incidents as &$incident) {
        if (isset($incident['incident_id'])) {
            $incident['incident_id'] =
                (int) $incident['incident_id'];
        }

        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] =
                    (float) $incident[$field];
            }
        }
    }

    unset($incident);

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {
    error_log(
        'MDRRMO incident list API error: ' .
        $e->getMessage()
    );

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}