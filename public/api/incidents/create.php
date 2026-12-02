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

function saveUploadedPhoto(array $input): string
{
    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    // 1. Check multipart file upload ($_FILES)
    foreach (['photo', 'image', 'file', 'photo_path'] as $field) {
        if (!empty($_FILES[$field]) && is_array($_FILES[$field]) && (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $tmpName = (string) $_FILES[$field]['tmp_name'];
            $origName = basename((string) ($_FILES[$field]['name'] ?? 'incident.jpg'));
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $ext = 'jpg';
            }
            $fileName = 'inc_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $destPath = $uploadDir . '/' . $fileName;

            if (move_uploaded_file($tmpName, $destPath)) {
                return 'uploads/' . $fileName;
            }
        }
    }

    // 2. Check base64 image string if sent in JSON/POST
    $base64Raw = trim((string) ($input['photo_base64'] ?? $input['image_base64'] ?? $input['photo_path'] ?? ''));
    if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,(.+)$/is', $base64Raw, $matches)) {
        $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
        $decoded = base64_decode($matches[2], true);
        if ($decoded !== false && strlen($decoded) > 0) {
            $fileName = 'inc_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $destPath = $uploadDir . '/' . $fileName;
            if (file_put_contents($destPath, $decoded) !== false) {
                return 'uploads/' . $fileName;
            }
        }
    }

    // 3. Keep explicit URL or path if already provided
    $existingPath = trim((string) ($input['photo_path'] ?? $input['photo_url'] ?? ''));
    return $existingPath;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.',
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
    $photoPath       = saveUploadedPhoto($input);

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
        'photo_path'     => $photoPath !== '' ? $photoPath : null,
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
