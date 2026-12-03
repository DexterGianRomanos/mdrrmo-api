<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Inserts an emergency report into public.emergency_incidents.
 * Creates the required PostGIS geom value from longitude/latitude.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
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

function readRequestPayload(): array
{
    if (!empty($_POST)) {
        return $_POST;
    }

    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    return [];
}

function getIncidentColumns(PDO $pdo): array
{
    $stmt = $pdo->prepare("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'emergency_incidents'
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    return array_flip(array_map('strval', $rows ?: []));
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {
    loadDatabaseHelper();
    $payload = readRequestPayload();

    $emergencyType = trim((string) ($payload['emergency_type'] ?? ''));
    $description = trim((string) ($payload['description'] ?? ''));
    $personsRaw = $payload['persons_affected'] ?? null;
    $latitudeRaw = $payload['latitude'] ?? null;
    $longitudeRaw = $payload['longitude'] ?? null;
    $accuracyRaw = $payload['gps_accuracy'] ?? ($payload['gps_accuracy_meters'] ?? null);

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Vehicular Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Storm / Typhoon',
        'Earthquake',
        'Other',
        'Other Hazard',
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.'
        ]);
    }

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int) $personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float) $latitudeRaw;
    $longitude = (float) $longitudeRaw;
    $personsAffected = (int) $personsRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float) $accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float) $accuracyRaw;
    }

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.'
            ]);
        }

        if ((int) $_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
            ]);
        }
    }

    $pdo = getDatabaseConnection();
    $cols = getIncidentColumns($pdo);

    $insertCols = [];
    $insertVals = [];
    $params = [];

    $addColumn = static function (string $col, string $sqlExpr, ?string $paramKey = null, mixed $value = null) use (&$cols, &$insertCols, &$insertVals, &$params): void {
        if (!isset($cols[$col])) {
            return;
        }
        $insertCols[] = $col;
        $insertVals[] = $sqlExpr;
        if ($paramKey !== null) {
            $params[$paramKey] = $value;
        }
    };

    $addColumn('emergency_type', ':emergency_type', ':emergency_type', $emergencyType);
    $addColumn('latitude', ':latitude', ':latitude', $latitude);
    $addColumn('longitude', ':longitude', ':longitude', $longitude);
    $addColumn('gps_accuracy', ':gps_accuracy', ':gps_accuracy', $accuracy);
    $addColumn('geom', 'ST_SetSRID(ST_MakePoint(:geom_longitude, :geom_latitude), 4326)');
    if (isset($cols['geom'])) {
        $params[':geom_longitude'] = $longitude;
        $params[':geom_latitude'] = $latitude;
    }
    $addColumn('description', ':description', ':description', $description);
    $addColumn('persons_affected', ':persons_affected', ':persons_affected', $personsAffected);
    $addColumn('status', "'reported'");
    $addColumn('reported_at', 'CURRENT_TIMESTAMP');
    $addColumn('created_at', 'CURRENT_TIMESTAMP');
    $addColumn('updated_at', 'CURRENT_TIMESTAMP');

    if (empty($insertCols)) {
        throw new RuntimeException('No matching columns found in public.emergency_incidents.');
    }

    $tsReturnCol = isset($cols['reported_at'])
        ? 'reported_at'
        : (isset($cols['created_at']) ? 'created_at' : null);

    $returningSql = $tsReturnCol !== null
        ? "RETURNING incident_id, {$tsReturnCol} AS reported_at"
        : 'RETURNING incident_id';

    $sql = sprintf(
        'INSERT INTO public.emergency_incidents (%s) VALUES (%s) %s',
        implode(', ', $insertCols),
        implode(', ', $insertVals),
        $returningSql
    );

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int) $incident['incident_id'],
        'reported_at' => $incident['reported_at'] ?? date(DATE_ATOM)
    ]);

} catch (Throwable $e) {
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}