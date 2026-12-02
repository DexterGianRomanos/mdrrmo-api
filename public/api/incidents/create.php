<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/db_connection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.',
    ]);
}

try {
    $rawBody = file_get_contents('php://input');
    $jsonData = json_decode($rawBody ?: '', true);
    $input = is_array($jsonData) ? $jsonData : $_POST;

    $urgencyLevel    = trim((string) ($input['urgency_level'] ?? $input['urgency'] ?? 'urgent'));
    $emergencyType   = trim((string) ($input['emergency_type'] ?? $input['type'] ?? 'General Emergency'));
    $barangay        = trim((string) ($input['barangay'] ?? ''));
    $landmark        = trim((string) ($input['landmark'] ?? $input['nearest_landmark'] ?? ''));
    $description     = trim((string) ($input['description'] ?? ''));
    $personsAffected = (int) ($input['persons_affected'] ?? 1);
    $latitude        = isset($input['latitude']) && $input['latitude'] !== '' ? (float) $input['latitude'] : null;
    $longitude       = isset($input['longitude']) && $input['longitude'] !== '' ? (float) $input['longitude'] : null;
    $gpsAccuracy     = isset($input['gps_accuracy']) && $input['gps_accuracy'] !== '' ? (float) $input['gps_accuracy'] : null;
    $reporterName    = trim((string) ($input['reporter_name'] ?? ''));
    $contactNumber   = trim((string) ($input['contact_number'] ?? ''));
    $photoPath       = trim((string) ($input['photo_path'] ?? ''));

    if ($description === '' || $latitude === null || $longitude === null) {
        jsonResponse(422, [
            'success' => false,
            'message' => 'Description, latitude, and longitude are required.',
        ]);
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
            gps_accuracy,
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
            :gps_accuracy,
            ST_SetSRID(ST_MakePoint(:geom_lng, :geom_lat), 4326),
            :reporter_name,
            :contact_number,
            :photo_path,
            'received'
        )
        RETURNING incident_id, status, created_at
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
        ':gps_accuracy'     => $gpsAccuracy,
        ':geom_lng'         => $longitude,
        ':geom_lat'         => $latitude,
        ':reporter_name'    => $reporterName !== '' ? $reporterName : null,
        ':contact_number'   => $contactNumber !== '' ? $contactNumber : null,
        ':photo_path'       => $photoPath !== '' ? $photoPath : null,
    ]);

    $created = $stmt->fetch(PDO::FETCH_ASSOC);
    $incidentId = (int) $created['incident_id'];
    $referenceCode = 'MDR-' . str_pad((string) $incidentId, 4, '0', STR_PAD_LEFT);

    jsonResponse(201, [
        'success'        => true,
        'message'        => 'Emergency report submitted successfully.',
        'incident_id'    => $incidentId,
        'reference_code' => $referenceCode,
        'status'         => $created['status'],
        'created_at'     => $created['created_at'],
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident create API error: ' . $e->getMessage());

    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to submit incident report. Check the Render server logs.',
    ]);
}
