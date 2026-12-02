<?php

declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function jsonResponse(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.',
    ]);
}

try {
    $databaseUrl = getenv('DATABASE_URL');
    if (!$databaseUrl) {
        throw new RuntimeException('DATABASE_URL environment variable is not set.');
    }

    $parts = parse_url($databaseUrl);
    if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
        throw new RuntimeException('Invalid DATABASE_URL format.');
    }

    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;sslmode=require',
        $parts['host'],
        $parts['port'] ?? 5432,
        ltrim($parts['path'], '/')
    );

    $pdo = new PDO($dsn, $parts['user'] ?? '', $parts['pass'] ?? '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $rawId = trim((string) ($_GET['incident_id'] ?? $_GET['id'] ?? $_GET['code'] ?? ''));
    $numericId = (int) preg_replace('/[^0-9]/', '', $rawId);

    if ($numericId <= 0) {
        jsonResponse(400, [
            'success' => false,
            'message' => 'A valid incident ID or reference code (e.g., MDR-0001) is required.',
        ]);
    }

    $stmt = $pdo->prepare("
        SELECT
            incident_id,
            urgency_level,
            emergency_type,
            barangay,
            landmark,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            reporter_name,
            contact_number,
            photo_path,
            status,
            created_at
        FROM public.emergency_incidents
        WHERE incident_id = :incident_id
        LIMIT 1
    ");

    $stmt->execute([':incident_id' => $numericId]);
    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        jsonResponse(404, [
            'success' => false,
            'message' => 'Incident report not found.',
        ]);
    }

    $incident['incident_id'] = (int) $incident['incident_id'];
    $incident['reference_code'] = 'MDR-' . str_pad((string) $incident['incident_id'], 4, '0', STR_PAD_LEFT);

    foreach ([
        'persons_affected',
        'latitude',
        'longitude',
        'gps_accuracy',
    ] as $field) {
        if (
            array_key_exists($field, $incident) &&
            $incident[$field] !== null &&
            $incident[$field] !== '' &&
            is_numeric($incident[$field])
        ) {
            $incident[$field] = (float) $incident[$field];
        }
    }

    jsonResponse(200, [
        'success' => true,
        'message' => 'Incident report retrieved successfully.',
        'data'    => $incident,
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident view API error: ' . $e->getMessage());

    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident details. Check the Render server logs.',
    ]);
}
