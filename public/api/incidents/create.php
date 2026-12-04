<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Accepts JSON and multipart/form-data.
 * Saves emergency reports into PostgreSQL.
 * Generates PostGIS geometry using WGS84 coordinates.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-tgwz.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');
header('Vary: Origin');


/**
 * Standard JSON response.
 */
function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}


/**
 * Handle browser CORS preflight.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}


/**
 * Allow POST requests only.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}


try {

    /*
    |--------------------------------------------------------------------------
    | 1. DATABASE CONNECTION
    |--------------------------------------------------------------------------
    */

    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | 2. READ JSON OR FORMDATA REQUEST
    |--------------------------------------------------------------------------
    */

    $contentType = strtolower(
        trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])
    );

    if ($contentType === 'application/json') {

        $rawBody = file_get_contents('php://input');

        $decodedBody = json_decode(
            $rawBody === false ? '' : $rawBody,
            true
        );

        if (
            json_last_error() !== JSON_ERROR_NONE ||
            !is_array($decodedBody)
        ) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request body.'
            ]);
        }

        $input = $decodedBody;

    } elseif (
        $contentType === 'multipart/form-data' ||
        $contentType === 'application/x-www-form-urlencoded'
    ) {

        $input = $_POST;

    } else {

        respond(415, [
            'success' => false,
            'message' => 'Content-Type must be application/json or multipart/form-data.'
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 3. READ INPUT FIELDS
    |--------------------------------------------------------------------------
    */

    $readString = static function (
        array $source,
        string $key
    ): string {

        $value = $source[$key] ?? '';

        return is_scalar($value)
            ? trim((string) $value)
            : '';
    };

    $emergencyType = $readString($input, 'emergency_type');

    $description = $readString($input, 'description');

    $personsRaw = $input['persons_affected'] ?? null;

    $latitudeRaw = $input['latitude'] ?? null;

    $longitudeRaw = $input['longitude'] ?? null;

    $accuracyRaw = $input['gps_accuracy'] ?? null;


    /*
    |--------------------------------------------------------------------------
    | 4. VALIDATE EMERGENCY TYPE
    |--------------------------------------------------------------------------
    */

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


    /*
    |--------------------------------------------------------------------------
    | 5. VALIDATE DESCRIPTION
    |--------------------------------------------------------------------------
    */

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


    /*
    |--------------------------------------------------------------------------
    | 6. VALIDATE PERSONS AFFECTED
    |--------------------------------------------------------------------------
    */

    if (
        !is_scalar($personsRaw) ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Enter a valid whole number of persons affected.'
        ]);
    }

    $personsAffected = (int) $personsRaw;

    if (
        $personsAffected < 0 ||
        $personsAffected > 100000
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Persons affected must be between 0 and 100000.'
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 7. VALIDATE GPS COORDINATES
    |--------------------------------------------------------------------------
    */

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

        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 8. VALIDATE GPS ACCURACY
    |--------------------------------------------------------------------------
    */

    $accuracy = null;

    if (
        $accuracyRaw !== null &&
        $accuracyRaw !== ''
    ) {

        if (
            !is_scalar($accuracyRaw) ||
            !is_numeric($accuracyRaw)
        ) {

            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float) $accuracyRaw;

        if (
            !is_finite($accuracy) ||
            $accuracy < 0
        ) {

            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }
    }


    /*
    |--------------------------------------------------------------------------
    | 9. OPTIONAL PHOTO VALIDATION
    |--------------------------------------------------------------------------
    |
    | This validates multipart uploads.
    | It does not permanently store the photo.
    |
    */

    $photoFilename = null;

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {

            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.'
            ]);
        }

        if (
            (int) $_FILES['photo']['size'] >
            5 * 1024 * 1024
        ) {

            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        if (!is_uploaded_file($_FILES['photo']['tmp_name'])) {

            respond(422, [
                'success' => false,
                'message' => 'The uploaded photo could not be verified.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $mime = $finfo->file($_FILES['photo']['tmp_name']);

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

        // Keep only the file NAME the user sent (the image itself is not
        // stored). Strip any folder part and unsafe characters first.
        $cleanName = basename(
            str_replace('\\', '/', (string) ($_FILES['photo']['name'] ?? ''))
        );

        $cleanName = preg_replace('/[^A-Za-z0-9._ \-]/', '_', $cleanName);

        if (!is_string($cleanName) || trim($cleanName) === '') {
            $cleanName = 'photo';
        }

        $photoFilename = substr($cleanName, 0, 255);
    }


    /*
    |--------------------------------------------------------------------------
    | 10. CONNECT TO POSTGRESQL
    |--------------------------------------------------------------------------
    */

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {

        throw new RuntimeException(
            'getDatabaseConnection() did not return a PDO instance.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );


    /*
    |--------------------------------------------------------------------------
    | 11. INSERT EMERGENCY INCIDENT
    |--------------------------------------------------------------------------
    |
    | Uses PostGIS to create the geometry point.
    |
    | IMPORTANT:
    | This retains the database column names from your original code.
    |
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
            photo_filename,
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
            :photo_filename,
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

        ':persons_affected' => $personsAffected,

        ':photo_filename' => $photoFilename

    ]);


    /*
    |--------------------------------------------------------------------------
    | 12. GET INSERTED INCIDENT
    |--------------------------------------------------------------------------
    */

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {

        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | 13. SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    respond(201, [

        'success' => true,

        'message' => 'Emergency report submitted successfully.',

        'incident_id' => (int) $incident['incident_id'],

        'reported_at' => $incident['reported_at']

    ]);


} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | 14. ERROR LOGGING
    |--------------------------------------------------------------------------
    |
    | Detailed errors appear in Render Runtime Logs.
    | Technical details are hidden from public website visitors.
    |
    */

    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [

        'success' => false,

        'message' => 'Unable to save the emergency report. Check the Render server logs.'

    ]);
}
