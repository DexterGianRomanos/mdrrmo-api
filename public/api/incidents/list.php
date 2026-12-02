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
    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 100;
    $limit = max(1, min(500, $limit));

    $statusFilter = trim((string) ($_GET['status'] ?? ''));
    $params = [];

    $sql = "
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
    ";

    if ($statusFilter !== '') {
        $sql .= ' WHERE status = :status';
        $params[':status'] = $statusFilter;
    }

    $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($incidents as &$incident) {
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
    }

    unset($incident);

    jsonResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count'   => count($incidents),
        'data'    => $incidents,
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . $e->getMessage());

    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.',
    ]);
}
