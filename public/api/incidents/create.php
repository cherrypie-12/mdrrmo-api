
<?php
declare(strict_types=1);

/**
 * MDRRMO EMERGENCY REPORTING API
 * Municipality of Tomas Oppus, Southern Leyte
 *
 * Endpoint:
 * POST /api/incidents/create.php
 *
 * Database:
 * PostgreSQL + PostGIS
 *
 * Requires:
 * DATABASE_URL in Render environment variables.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-zx4l.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: no-store');

// --------------------------------------------------
// JSON RESPONSE
// --------------------------------------------------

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
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

// --------------------------------------------------
// HANDLE PREFLIGHT REQUEST
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// ALLOW POST ONLY
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(
        405,
        false,
        'Method not allowed. Use POST.'
    );
}

// --------------------------------------------------
// LOAD DATABASE CONNECTION
// --------------------------------------------------

// Expected structure:
// project/
// ├── src/db_connection.php
// └── api/incidents/create.php

$dbFile = __DIR__ . '/../../src/db_connection.php';

if (!is_file($dbFile)) {
    error_log(
        'MDRRMO ERROR: Database helper not found: ' . $dbFile
    );

    respond(
        500,
        false,
        'Server database configuration file is missing.'
    );
}

require_once $dbFile;

// --------------------------------------------------
// VALIDATE DATABASE HELPER
// --------------------------------------------------

if (!function_exists('getDatabaseConnection')) {
    error_log(
        'MDRRMO ERROR: getDatabaseConnection() is unavailable.'
    );

    respond(
        500,
        false,
        'Database connection function is unavailable.'
    );
}

// --------------------------------------------------
// GET FORM DATA
// --------------------------------------------------

$emergencyType = trim(
    (string) ($_POST['emergency_type'] ?? '')
);

$description = trim(
    (string) ($_POST['description'] ?? '')
);

$personsAffectedRaw = $_POST['persons_affected'] ?? null;

$latitudeRaw = $_POST['latitude'] ?? null;
$longitudeRaw = $_POST['longitude'] ?? null;
$accuracyRaw = $_POST['gps_accuracy'] ?? null;

// --------------------------------------------------
// VALIDATE REQUIRED FIELDS
// --------------------------------------------------

if (
    $emergencyType === '' ||
    $description === '' ||
    $personsAffectedRaw === null ||
    $latitudeRaw === null ||
    $longitudeRaw === null
) {
    respond(
        422,
        false,
        'Please complete all required fields.'
    );
}

if (
    strlen($emergencyType) > 100 ||
    strlen($description) > 10000
) {
    respond(
        422,
        false,
        'Some submitted fields exceed the allowed length.'
    );
}

// --------------------------------------------------
// VALIDATE PERSONS AFFECTED
// --------------------------------------------------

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

// --------------------------------------------------
// VALIDATE GPS COORDINATES
// --------------------------------------------------

if (
    !is_numeric($latitudeRaw) ||
    !is_numeric($longitudeRaw)
) {
    respond(
        422,
        false,
        'Invalid GPS coordinates.'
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

// --------------------------------------------------
// VALIDATE GPS ACCURACY
// --------------------------------------------------

$gpsAccuracy = null;

if ($accuracyRaw !== null && $accuracyRaw !== '') {
    if (
        !is_numeric($accuracyRaw) ||
        !is_finite((float) $accuracyRaw) ||
        (float) $accuracyRaw < 0 ||
        (float) $accuracyRaw > 100000
    ) {
        respond(
            422,
            false,
            'Invalid GPS accuracy value.'
        );
    }

    $gpsAccuracy = (float) $accuracyRaw;
}

// --------------------------------------------------
// OPTIONAL PHOTO VALIDATION
// NOTE: This code validates the photo but does not
// upload or save it to permanent storage.
// --------------------------------------------------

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

    $maxFileSize = 5 * 1024 * 1024;

    if ($photo['size'] > $maxFileSize) {
        respond(
            422,
            false,
            'Photo must not exceed 5 MB.'
        );
    }

    $allowedMimeTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
    ];

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($photo['tmp_name']);

    if (!in_array($mimeType, $allowedMimeTypes, true)) {
        respond(
            422,
            false,
            'Only JPG, PNG, and WEBP photos are allowed.'
        );
    }

    $photoUploaded = true;
}

// --------------------------------------------------
// CONNECT TO DATABASE
// --------------------------------------------------

try {
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a PDO connection.'
        );
    }

    // --------------------------------------------------
    // INSERT EMERGENCY REPORT
    // --------------------------------------------------

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            reported_at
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
            CURRENT_TIMESTAMP
        )
        RETURNING
            id,
            reported_at
    ";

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

    if (!$incident || !isset($incident['id'])) {
        throw new RuntimeException(
            'Emergency report was not returned after insertion.'
        );
    }

    $pdo->commit();

    // --------------------------------------------------
    // SUCCESS RESPONSE
    // --------------------------------------------------

    respond(
        201,
        true,
        'Emergency report submitted successfully.',
        [
            'incident_id' => $incident['id'],
            'reported_at' => $incident['reported_at'],
            'photo_received' => $photoUploaded
        ]
    );

} catch (Throwable $e) {

    // Roll back incomplete database transactions.
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Keep detailed error information in Render logs.
    error_log(
        'MDRRMO EMERGENCY REPORT ERROR: ' .
        $e->getMessage()
    );

    // Do not expose database credentials or SQL errors.
    respond(
        500,
        false,
        'Unable to save the emergency report. Please try again.'
    );
}
