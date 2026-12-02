<?php

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed. Use POST.']);
    exit;
}

try {
    $dbPath = file_exists(__DIR__ . '/../../config/db.php')
        ? __DIR__ . '/../../config/db.php'
        : __DIR__ . '/../../../config/db.php';

    require_once $dbPath;

    $rawBody = file_get_contents('php://input');
    $jsonData = json_decode($rawBody, true);
    $input = is_array($jsonData) ? $jsonData : $_POST;

    $urgencyLevel    = trim((string)($input['urgency_level'] ?? $input['urgency'] ?? 'urgent'));
    $emergencyType   = trim((string)($input['emergency_type'] ?? $input['type'] ?? 'General Emergency'));
    $barangay        = trim((string)($input['barangay'] ?? ''));
    $landmark        = trim((string)($input['landmark'] ?? $input['nearest_landmark'] ?? ''));
    $description     = trim((string)($input['description'] ?? ''));
    $personsAffected = (int)($input['persons_affected'] ?? 1);
    $latitude        = isset($input['latitude']) ? (float)$input['latitude'] : null;
    $longitude       = isset($input['longitude']) ? (float)$input['longitude'] : null;
    $reporterName    = trim((string)($input['reporter_name'] ?? ''));
    $contactNumber   = trim((string)($input['contact_number'] ?? ''));
    $photoPath       = trim((string)($input['photo_path'] ?? ''));

    if ($description === '' || $latitude === null || $longitude === null) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'message' => 'Description, latitude, and longitude are required.',
        ]);
        exit;
    }

    $sql = "
        INSERT INTO public.emergency_incidents (
            urgency_level,
            emergency_type,
            barangay,
            landmark,
            description,
            persons_affected,
            latitude,
            longitude,
            geom,
            reporter_name,
            contact_number,
            photo_path,
            status
        ) VALUES (
            :urgency_level,
            :emergency_type,
            :barangay,
            :landmark,
            :description,
            :persons_affected,
            :latitude,
            :longitude,
            ST_SetSRID(ST_MakePoint(:geom_lng, :geom_lat), 4326),
            :reporter_name,
            :contact_number,
            :photo_path,
            'received'
        )
        RETURNING id, status, created_at
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':urgency_level'    => $urgencyLevel,
        ':emergency_type'   => $emergencyType,
        ':barangay'         => $barangay !== '' ? $barangay : null,
        ':landmark'         => $landmark !== '' ? $landmark : null,
        ':description'      => $description,
        ':persons_affected' => max(0, $personsAffected),
        ':latitude'         => $latitude,
        ':longitude'        => $longitude,
        ':geom_lng'         => $longitude,
        ':geom_lat'         => $latitude,
        ':reporter_name'    => $reporterName !== '' ? $reporterName : null,
        ':contact_number'   => $contactNumber !== '' ? $contactNumber : null,
        ':photo_path'       => $photoPath !== '' ? $photoPath : null,
    ]);

    $created = $stmt->fetch();
    $refCode = 'MDR-' . str_pad((string)$created['id'], 4, '0', STR_PAD_LEFT);

    http_response_code(201);
    echo json_encode([
        'success'        => true,
        'id'             => (int)$created['id'],
        'reference_code' => $refCode,
        'status'         => $created['status'],
        'created_at'     => $created['created_at'],
        'message'        => 'Incident report logged successfully.',
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident create API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to submit incident report. Check the Render server logs.',
    ]);
}
