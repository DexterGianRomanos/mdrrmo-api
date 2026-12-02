<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/db_connection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.',
    ]);
}

try {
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
