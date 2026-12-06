<?php
declare(strict_types=1);

/**
 * MDRRMO INCIDENT DETAILS API
 * Municipality of Tomas Oppus, Southern Leyte
 *
 * GET /api/incidents/view.php?id=1
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store');

// JSON RESPONSE
function incidentViewResponse(
    int $statusCode,
    array $payload
): void {

    http_response_code($statusCode);

    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {

        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE |
            JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    exit;
}

// HANDLE CORS PREFLIGHT
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {

    http_response_code(204);
    exit;
}

// ALLOW GET AND HEAD
if (!in_array(
    $_SERVER['REQUEST_METHOD'],
    ['GET', 'HEAD'],
    true
)) {
    header('Allow: GET, HEAD, OPTIONS');

    incidentViewResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

try {

    // LOAD DATABASE CONNECTION
    $databaseFile = __DIR__
        . '/../../../src/db_connection.php';

    if (
        !is_file($databaseFile) ||
        !is_readable($databaseFile)
    ) {
        throw new RuntimeException(
            'Database connection helper not found: '
            . $databaseFile
        );
    }

    require_once $databaseFile;

    // VALIDATE DATABASE CONNECTION FUNCTION
    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is unavailable.'
        );
    }

    // VALIDATE INCIDENT ID
    $incidentId = filter_var(
        $_GET['id'] ?? $_GET['incident_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (
        $incidentId === false ||
        $incidentId === null ||
        $incidentId <= 0
    ) {
        incidentViewResponse(400, [
            'success' => false,
            'message' => 'A valid incident ID is required.'
        ]);
    }

    // CONNECT TO POSTGRESQL
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid PostgreSQL PDO connection.'
        );
    }

    // RETRIEVE INCIDENT DETAILS
    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at,
            updated_at
        FROM public.emergency_incidents
        WHERE incident_id = :incident_id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(
        ':incident_id',
        $incidentId,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    // INCIDENT NOT FOUND
    if (!$incident) {
        incidentViewResponse(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    // CONVERT INCIDENT ID
    $incident['incident_id'] =
        (int) $incident['incident_id'];

    // CONVERT PERSONS AFFECTED
    if ($incident['persons_affected'] !== null) {

        $incident['persons_affected'] =
            (int) $incident['persons_affected'];
    }

    // CONVERT GPS VALUES
    foreach (
        ['latitude', 'longitude', 'gps_accuracy']
        as $field
    ) {
        if (
            isset($incident[$field]) &&
            is_numeric($incident[$field])
        ) {
            $incident[$field] =
                (float) $incident[$field];
        }
    }

    // SUCCESS RESPONSE
    incidentViewResponse(200, [
        'success' => true,
        'message' => 'Incident retrieved successfully.',
        'data' => $incident
    ]);

} catch (Throwable $e) {

    // LOG TECHNICAL ERRORS
    error_log(
        'MDRRMO VIEW INCIDENT ERROR: '
        . get_class($e)
        . ': '
        . $e->getMessage()
    );

    // ERROR RESPONSE
    incidentViewResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident details. Check the Render server logs.'
    ]);
}
