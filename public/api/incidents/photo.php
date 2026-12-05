<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident Photo API
 *
 * Endpoint:
 * GET /api/incidents/photo.php?incident_id=12
 *
 * Returns the stored incident photo (image bytes).
 * Protected by the same Command Center access key as list.php.
 */

header('Access-Control-Allow-Origin: https://mdrrmo-command-f6ij.hatchable.site');
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

/**
 * Send a JSON error (used for every non-image response).
 */
function mdrrmoPhotoError(int $statusCode, string $message): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        ['success' => false, 'message' => $message],
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

/**
 * Handle CORS preflight requests.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Only GET requests are allowed.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    mdrrmoPhotoError(405, 'Method not allowed. Use GET.');
}

/**
 * Require the Command Center access key (same rule as list.php).
 */
$expectedKey = (string) getenv('COMMAND_CENTER_KEY');

$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';

if ($authHeader === '' && function_exists('apache_request_headers')) {
    $authHeader = array_change_key_case(apache_request_headers())['authorization'] ?? '';
}

$givenKey = preg_match('/^Bearer\s+(.+)$/i', (string) $authHeader, $m)
    ? trim($m[1]) : '';

if ($expectedKey === '') {
    mdrrmoPhotoError(503, 'Command Center access is not configured.');
}

if ($givenKey === '' || !hash_equals($expectedKey, $givenKey)) {
    mdrrmoPhotoError(401, 'Access key required or invalid.');
}

/**
 * Validate the incident id.
 */
$incidentId = filter_input(INPUT_GET, 'incident_id', FILTER_VALIDATE_INT);

if ($incidentId === false || $incidentId === null || $incidentId < 1) {
    mdrrmoPhotoError(422, 'A valid incident_id is required.');
}

try {

    $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!is_file($databaseFile) || !is_readable($databaseFile)) {
        throw new RuntimeException(
            'Database connection helper not found or unreadable: ' . $databaseFile
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined in db_connection.php.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $pdo->prepare('
        SELECT photo_data, photo_mime
        FROM public.emergency_incidents
        WHERE incident_id = :incident_id
        LIMIT 1
    ');

    $stmt->bindValue(':incident_id', $incidentId, PDO::PARAM_INT);
    $stmt->execute();

    $stmt->bindColumn(1, $photoData, PDO::PARAM_LOB);
    $stmt->bindColumn(2, $photoMime, PDO::PARAM_STR);

    if (!$stmt->fetch(PDO::FETCH_BOUND) || $photoData === null) {
        mdrrmoPhotoError(404, 'No photo is stored for this incident.');
    }

    // pdo_pgsql returns BYTEA as a stream resource.
    $bytes = is_resource($photoData)
        ? stream_get_contents($photoData)
        : (string) $photoData;

    if ($bytes === false || $bytes === '') {
        mdrrmoPhotoError(404, 'No photo is stored for this incident.');
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    if (!in_array($photoMime, $allowedMimes, true)) {
        // Never serve anything that is not a known image type.
        mdrrmoPhotoError(415, 'The stored file is not a supported image.');
    }

    http_response_code(200);
    header('Content-Type: ' . $photoMime);
    header('Content-Length: ' . strlen($bytes));

    echo $bytes;
    exit;

} catch (Throwable $e) {

    error_log(
        'MDRRMO incident photo API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    mdrrmoPhotoError(500, 'Unable to retrieve the photo. Check the Render server logs.');
}
