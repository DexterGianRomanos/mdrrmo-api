<?php

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $dbPath = file_exists(__DIR__ . '/../../config/db.php')
        ? __DIR__ . '/../../config/db.php'
        : __DIR__ . '/../../../config/db.php';

    require_once $dbPath;

    $stmt = $pdo->query("
        SELECT
            id,
            urgency_level,
            emergency_type,
            barangay,
            landmark,
            description,
            persons_affected,
            latitude,
            longitude,
            reporter_name,
            contact_number,
            photo_path,
            status,
            created_at
        FROM public.emergency_incidents
        ORDER BY created_at DESC
    ");

    $incidents = $stmt->fetchAll();

    foreach ($incidents as &$incident) {
        $incident['reference_code'] = 'MDR-' . str_pad((string)$incident['id'], 4, '0', STR_PAD_LEFT);
    }

    echo json_encode([
        'success'   => true,
        'count'     => count($incidents),
        'incidents' => $incidents,
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.',
    ]);
}
