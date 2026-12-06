<?php
declare(strict_types=1);

/**
 * MDRRMO EMERGENCY REPORTING API
 * Municipality of Tomas Oppus, Southern Leyte
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-zx4l.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: no-store');

// JSON RESPONSE
function respond(
    int $status,
    bool $success,
    string $message,
    array $data = []
): void {
    http_response_code($status);

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message
        ], $data),
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// HANDLE CORS PREFLIGHT
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ALLOW POST ONLY
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(
        405,
        false,
        'Method not allowed. Use POST.'
    );
}

try {

    // LOAD DATABASE CONNECTION
    $dbFile = __DIR__
        . '/../../../src/db_connection.php';

    if (!is_file($dbFile) || !is_readable($dbFile)) {
        throw new RuntimeException(
            'Database helper not found or unreadable: '
            . $dbFile
        );
    }

    require_once $dbFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is unavailable.'
        );
    }

    // GET FORM DATA
    $emergencyType = trim(
        (string) ($_POST['emergency_type'] ?? '')
    );

    $description = trim(
        (string) ($_POST['description'] ?? '')
    );

    $personsAffectedRaw =
        $_POST['persons_affected'] ?? null;

    $latitudeRaw = $_POST['latitude'] ?? null;

    $longitudeRaw = $_POST['longitude'] ?? null;

    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // ALLOWED EMERGENCY TYPES
    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array(
        $emergencyType,
        $allowedTypes,
        true
    )) {
        respond(
            422,
            false,
            'Please select a valid emergency type.'
        );
    }

    // VALIDATE DESCRIPTION
    if ($description === '') {
        respond(
            422,
            false,
            'Please describe the emergency.'
        );
    }

    if (strlen($description) > 5000) {
        respond(
            422,
            false,
            'Description must not exceed 5000 bytes.'
        );
    }

    // VALIDATE PERSONS AFFECTED
    $personsAffected = filter_var(
        $personsAffectedRaw,
        FILTER_VALIDATE_INT
    );

    if (
        $personsAffected === false ||
        $personsAffected < 0 ||
        $personsAffected > 1000000
    ) {
        respond(
            422,
            false,
            'Invalid number of persons affected.'
        );
    }

    // VALIDATE GPS COORDINATES
    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(
            422,
            false,
            'Valid GPS coordinates are required.'
        );
    }

    $latitude = (float) $latitudeRaw;
    $longitude = (float) $longitudeRaw;

    if (
        !is_finite($latitude) ||
        !is_finite($longitude) ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond(
            422,
            false,
            'GPS coordinates are outside valid ranges.'
        );
    }

    // VALIDATE GPS ACCURACY
    $gpsAccuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_numeric($accuracyRaw) ||
            !is_finite((float) $accuracyRaw) ||
            (float) $accuracyRaw < 0
        ) {
            respond(
                422,
                false,
                'GPS accuracy must be a non-negative number.'
            );
        }

        $gpsAccuracy = (float) $accuracyRaw;
    }

    // OPTIONAL PHOTO VALIDATION
    // Photo is validated but not permanently stored.
    $photoUploaded = false;

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {
            respond(
                422,
                false,
                'Photo upload failed.'
            );
        }

        if ($photo['size'] > 5 * 1024 * 1024) {
            respond(
                422,
                false,
                'Photo must not exceed 5 MB.'
            );
        }

        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        $fileInfo = new finfo(FILEINFO_MIME_TYPE);

        $mimeType = $fileInfo->file(
            $photo['tmp_name']
        );

        if (!in_array(
            $mimeType,
            $allowedMimeTypes,
            true
        )) {
            respond(
                422,
                false,
                'Only JPG, PNG, WEBP, and GIF photos are allowed.'
            );
        }

        $photoUploaded = true;
    }

    // CONNECT TO POSTGRESQL
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid PostgreSQL PDO connection.'
        );
    }

    // INSERT EMERGENCY REPORT
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :description,
            :persons_affected,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(
                    :longitude_geom,
                    :latitude_geom
                ),
                4326
            ),
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING
            incident_id,
            reported_at
    ";

    // START TRANSACTION
    $pdo->beginTransaction();

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $gpsAccuracy,
        ':longitude_geom' => $longitude,
        ':latitude_geom' => $latitude
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$incident ||
        !isset($incident['incident_id'])
    ) {
        throw new RuntimeException(
            'Emergency report was not returned after insertion.'
        );
    }

    // SAVE TRANSACTION
    $pdo->commit();

    // SUCCESS RESPONSE
    respond(
        201,
        true,
        'Emergency report submitted successfully.',
        [
            'incident_id' =>
                (int) $incident['incident_id'],

            'reported_at' =>
                $incident['reported_at'],

            'status' => 'reported',

            'photo_received' => $photoUploaded,

            'photo_saved' => false
        ]
    );

} catch (Throwable $e) {

    // ROLLBACK FAILED TRANSACTION
    if (
        isset($pdo) &&
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    // LOG TECHNICAL ERRORS
    error_log(
        'MDRRMO CREATE INCIDENT ERROR: '
        . get_class($e)
        . ': '
        . $e->getMessage()
    );

    // ERROR RESPONSE
    respond(
        500,
        false,
        'Unable to save the emergency report. Check the Render server logs.'
    );
}
