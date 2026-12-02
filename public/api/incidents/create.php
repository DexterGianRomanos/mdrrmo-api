<?php
// public/api/incidents/create.php

require_once __DIR__ . '/../../../src/database.php';

sendCorsHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(405, ['success' => false, 'error' => 'Method not allowed. Use POST.']);
}

// Support both JSON payloads and multipart/form-data (when uploading a photo)
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
} else {
    $input = $_POST;
}

$emergencyType = trim((string)($input['emergency_type'] ?? ''));
$description = trim((string)($input['description'] ?? ''));
$personsAffected = isset($input['persons_affected']) ? (int)$input['persons_affected'] : 0;
$latitude = isset($input['latitude']) && $input['latitude'] !== '' ? (float)$input['latitude'] : null;
$longitude = isset($input['longitude']) && $input['longitude'] !== '' ? (float)$input['longitude'] : null;

// Validate submitted data
if ($emergencyType === '') {
    jsonResponse(400, ['success' => false, 'error' => 'emergency_type is required.']);
}
if (strlen($description) < 5) {
    jsonResponse(400, ['success' => false, 'error' => 'description must be at least 5 characters.']);
}
if ($personsAffected < 0) {
    jsonResponse(400, ['success' => false, 'error' => 'persons_affected cannot be negative.']);
}
if ($latitude === null || $latitude < -90 || $latitude > 90) {
    jsonResponse(400, ['success' => false, 'error' => 'Valid latitude (-90 to 90) is required.']);
}
if ($longitude === null || $longitude < -180 || $longitude > 180) {
    jsonResponse(400, ['success' => false, 'error' => 'Valid longitude (-180 to 180) is required.']);
}

// Handle optional image upload
$photoPath = null;
if (!empty($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
    $file = $_FILES['photo'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        jsonResponse(400, ['success' => false, 'error' => 'Failed to upload photo.']);
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        jsonResponse(413, ['success' => false, 'error' => 'Photo exceeds 5 MB limit.']);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!isset($allowedMimes[$mime])) {
        jsonResponse(415, ['success' => false, 'error' => 'Only JPG, PNG, and WebP images are allowed.']);
    }

    $uploadDir = __DIR__ . '/../../uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowedMimes[$mime];
    $destination = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        jsonResponse(500, ['success' => false, 'error' => 'Could not save uploaded file.']);
    }

    $photoPath = '/uploads/' . $filename;
}

try {
    $pdo = Database::connect();

    $sql = "INSERT INTO public.emergency_incidents
                (emergency_type, description, persons_affected, latitude, longitude, geom, photo_path)
            VALUES
                (:emergency_type, :description, :persons_affected, :latitude, :longitude,
                 ST_SetSRID(ST_MakePoint(:lng_geom, :lat_geom), 4326), :photo_path)
            RETURNING id, emergency_type, persons_affected, latitude, longitude, status, created_at";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':emergency_type'   => $emergencyType,
        ':description'      => $description,
        ':persons_affected' => $personsAffected,
        ':latitude'         => $latitude,
        ':longitude'        => $longitude,
        ':lng_geom'         => $longitude,
        ':lat_geom'         => $latitude,
        ':photo_path'       => $photoPath,
    ]);

    $incident = $stmt->fetch();

    jsonResponse(201, [
        'success'  => true,
        'message'  => 'Emergency report saved successfully.',
        'incident' => $incident,
    ]);
} catch (Throwable $e) {
    jsonResponse(500, [
        'success' => false,
        'error'   => 'Database error while saving incident report.',
    ]);
}
