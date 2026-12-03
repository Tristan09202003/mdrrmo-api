
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Accepts JSON and multipart/form-data.
 * Stores emergency reports and optional image files in PostgreSQL BYTEA.
 */

// IMPORTANT: This file must start with <?php as its very first bytes.
// Do not add a blank line, spaces, or a UTF-8 BOM before the opening tag.

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-tgwz.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Max-Age: 86400');
header('Vary: Origin');

ini_set('display_errors', '0');
ini_set('log_errors', '1');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

// Handle CORS preflight.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// POST only.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {
    // 1. DATABASE CONNECTION
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // 2. READ JSON OR FORM DATA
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

    // 3. READ INPUT FIELDS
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

    // 4. VALIDATE EMERGENCY TYPE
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

    // 5. VALIDATE DESCRIPTION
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

    // 6. VALIDATE PERSONS AFFECTED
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

    if ($personsAffected < 0 || $personsAffected > 100000) {
        respond(422, [
            'success' => false,
            'message' => 'Persons affected must be between 0 and 100000.'
        ]);
    }

    // 7. VALIDATE GPS COORDINATES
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

    // 8. VALIDATE GPS ACCURACY
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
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

        if (!is_finite($accuracy) || $accuracy < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }
    }

    // 9. VALIDATE AND READ THE OPTIONAL PHOTO
    $photoDataBase64 = null;
    $photoMimeType = null;
    $photoFilename = null;

    if (isset($_FILES['photo'])) {
        $photo = $_FILES['photo'];
        $uploadError = (int) ($photo['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($uploadError !== UPLOAD_ERR_NO_FILE) {
            if ($uploadError !== UPLOAD_ERR_OK) {
                respond(422, [
                    'success' => false,
                    'message' => 'The photo upload failed. Please try again.'
                ]);
            }

            $temporaryPath = (string) ($photo['tmp_name'] ?? '');

            if (
                $temporaryPath === '' ||
                !is_uploaded_file($temporaryPath)
            ) {
                respond(422, [
                    'success' => false,
                    'message' => 'The uploaded photo could not be verified.'
                ]);
            }

            $actualSize = filesize($temporaryPath);

            if (
                $actualSize === false ||
                $actualSize <= 0 ||
                $actualSize > 5 * 1024 * 1024
            ) {
                respond(422, [
                    'success' => false,
                    'message' => 'The photo must be greater than 0 bytes and must not exceed 5 MB.'
                ]);
            }

            if (!class_exists('finfo')) {
                throw new RuntimeException(
                    'The PHP fileinfo extension is not available.'
                );
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($temporaryPath);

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

            if (@getimagesize($temporaryPath) === false) {
                respond(422, [
                    'success' => false,
                    'message' => 'The uploaded file is not a valid image.'
                ]);
            }

            $photoBinary = file_get_contents($temporaryPath);

            if ($photoBinary === false) {
                throw new RuntimeException(
                    'Unable to read the uploaded image.'
                );
            }

            // Convert binary data to Base64 for safe PDO parameter handling.
            $photoDataBase64 = base64_encode($photoBinary);
            $photoMimeType = $mime;

            // Store the original filename, not a local filesystem path.
            $originalFilename = basename(
                str_replace(
                    '\\',
                    '/',
                    (string) ($photo['name'] ?? 'photo')
                )
            );

            $photoFilename = preg_replace(
                '/[\x00-\x1F\x7F]/',
                '',
                $originalFilename
            );

            $photoFilename = substr(
                $photoFilename ?: 'photo',
                0,
                255
            );
        }
    }

    // 10. CONNECT TO POSTGRESQL
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection helper did not return a PDO instance.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    // 11. INSERT INCIDENT AND OPTIONAL IMAGE
    // PostgreSQL decode() converts Base64 text into BYTEA.
    // When no image is uploaded, photo_data remains NULL.

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            photo_data,
            photo_mime_type,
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
            decode(:photo_data_base64, 'base64'),
            :photo_mime_type,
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
        ':photo_data_base64' => $photoDataBase64,
        ':photo_mime_type' => $photoMimeType,
        ':photo_filename' => $photoFilename
    ]);

    // 12. CONFIRM THE INSERT
    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    // 13. SUCCESS RESPONSE
    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int) $incident['incident_id'],
        'reported_at' => $incident['reported_at'],
        'has_photo' => $photoDataBase64 !== null
    ]);

} catch (Throwable $e) {
    // Technical details are recorded in Render Runtime Logs.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
