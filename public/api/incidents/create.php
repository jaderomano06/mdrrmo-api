
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 *
 * Endpoint: POST /api/incidents/create.php
 * Municipality: Tomas Oppus, Southern Leyte
 *
 * Database: PostgreSQL + PostGIS
 * Table: public.emergency_incidents
 */

// ==========================================
// 1. CORS CONFIGURATION
// ==========================================

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-t302.hatchable.site',
    'https://mdrrmo-emergency-uyf0.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
}

header('Access-Control-Allow-Origin: https://mdrrmo-constituents-t302.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');

// ==========================================
// 2. JSON RESPONSE FUNCTION
// ==========================================

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// ==========================================
// 3. HANDLE PREFLIGHT REQUEST
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ==========================================
// 4. ALLOW POST ONLY
// ==========================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// ==========================================
// 5. PROCESS EMERGENCY REPORT
// ==========================================

try {

    // ======================================
    // 5.1 DATABASE CONNECTION
    // ======================================

    // Assumes:
    // repository/
    //   api/
    //     incidents/
    //       create.php
    //   src/
    //     db_connection.php

    require_once __DIR__ . '/../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    // ======================================
    // 5.2 GET FORM DATA
    // ======================================

    $emergencyType = trim(
        (string)($_POST['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($_POST['description'] ?? '')
    );

    $personsRaw = $_POST['persons_affected'] ?? null;

    $latitudeRaw = $_POST['latitude'] ?? null;

    $longitudeRaw = $_POST['longitude'] ?? null;

    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // ======================================
    // 5.3 VALIDATE EMERGENCY TYPE
    // ======================================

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

    if (!in_array($emergencyType, $allowedTypes, true)) {

        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // ======================================
    // 5.4 VALIDATE DESCRIPTION
    // ======================================

    if ($description === '') {

        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {

        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.'
        ]);
    }

    // ======================================
    // 5.5 VALIDATE PERSONS AFFECTED
    // ======================================

    if (
        !is_scalar($personsRaw) ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    // ======================================
    // 5.6 VALIDATE GPS COORDINATES
    // ======================================

    if (
        !is_scalar($latitudeRaw) ||
        !is_scalar($longitudeRaw) ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;

    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {

        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    // ======================================
    // 5.7 VALIDATE GPS ACCURACY
    // ======================================

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_scalar($accuracyRaw) ||
            !is_numeric($accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {

            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // ======================================
    // 5.8 VALIDATE OPTIONAL PHOTO
    // ======================================

    // IMPORTANT:
    // This validates the photo only.
    // It does not permanently store uploaded images.

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {

            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.'
            ]);
        }

        if ($photo['size'] > 5 * 1024 * 1024) {

            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        if (!is_uploaded_file($photo['tmp_name'])) {

            respond(422, [
                'success' => false,
                'message' => 'Invalid uploaded photo.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $mime = $finfo->file($photo['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {

            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
            ]);
        }
    }

    // ======================================
    // 6. INSERT INTO POSTGRESQL DATABASE
    // ======================================

    /*
     * IMPORTANT:
     *
     * This query assumes the existing table has:
     *
     * incident_id
     * emergency_type
     * latitude
     * longitude
     * gps_accuracy
     * geom
     * description
     * persons_affected
     * status
     * reported_at
     * updated_at
     *
     * Verify these columns against your actual
     * production database before deploying.
     *
     * Longitude comes before latitude in ST_MakePoint.
     */

    $sql = "
        INSERT INTO public.emergency_incidents (

            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at

        )

        VALUES (

            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,

            ST_SetSRID(
                ST_MakePoint(
                    :geom_longitude,
                    :geom_latitude
                ),
                4326
            ),

            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP

        )

        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([

        ':emergency_type' => $emergencyType,

        ':latitude' => $latitude,

        ':longitude' => $longitude,

        ':gps_accuracy' => $accuracy,

        ':geom_longitude' => $longitude,

        ':geom_latitude' => $latitude,

        ':description' => $description,

        ':persons_affected' => $personsAffected

    ]);

    // ======================================
    // 7. GET CREATED INCIDENT
    // ======================================

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {

        throw new RuntimeException(
            'Database did not return the created incident.'
        );
    }

    // ======================================
    // 8. SUCCESS RESPONSE
    // ======================================

    respond(201, [

        'success' => true,

        'message' => 'Emergency report submitted successfully.',

        'incident_id' => (int)$incident['incident_id'],

        'reported_at' => $incident['reported_at']

    ]);

} catch (Throwable $e) {

    // ======================================
    // 9. ERROR LOGGING
    // ======================================

    // Detailed errors are stored in Render logs.
    // Never expose database credentials or SQL
    // errors to public website visitors.

    error_log(
        'MDRRMO CREATE INCIDENT ERROR: ' .
        get_class($e) . ': ' .
        $e->getMessage()
    );

    respond(500, [

        'success' => false,

        'message' => 'Unable to save the emergency report. Check the Render server logs.'

    ]);
}
