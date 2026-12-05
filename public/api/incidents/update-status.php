<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-command-f6ij.hatchable.site');
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store');

function mdrrmoUpdateResponse(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* ---- Access key: same COMMAND_CENTER_KEY used by list.php (fails closed) ---- */
$expectedKey = (string) getenv('COMMAND_CENTER_KEY');
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';

if ($authHeader === '' && function_exists('apache_request_headers')) {
    $authHeader = array_change_key_case(apache_request_headers())['authorization'] ?? '';
}

$givenKey = preg_match('/^Bearer\s+(.+)$/i', (string) $authHeader, $m) ? trim($m[1]) : '';

if ($expectedKey === '') {
    mdrrmoUpdateResponse(503, ['success' => false, 'message' => 'Command Center access is not configured.']);
}
if ($givenKey === '' || !hash_equals($expectedKey, $givenKey)) {
    mdrrmoUpdateResponse(401, ['success' => false, 'message' => 'Access key required or invalid.']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$pdo = null;

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';
    $pdo = getDatabaseConnection();

    /* ---- GET ?incident_id=N : action history for one incident ---- */
    if ($method === 'GET') {
        $id = filter_input(INPUT_GET, 'incident_id', FILTER_VALIDATE_INT);
        if (!$id) {
            mdrrmoUpdateResponse(422, ['success' => false, 'message' => 'incident_id is required.']);
        }
        $stmt = $pdo->prepare(
            'SELECT action_id, incident_id, status, responder_name, responder_type,
                    responder_contact, remarks, created_at
             FROM public.incident_actions
             WHERE incident_id = :id
             ORDER BY created_at DESC, action_id DESC
             LIMIT 100'
        );
        $stmt->execute([':id' => $id]);
        mdrrmoUpdateResponse(200, ['success' => true, 'data' => $stmt->fetchAll()]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST, OPTIONS');
        mdrrmoUpdateResponse(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    /* ---- POST: change status and/or record responder activity ---- */
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) {
        mdrrmoUpdateResponse(422, ['success' => false, 'message' => 'Send a JSON body.']);
    }

    $id = filter_var($in['incident_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) {
        mdrrmoUpdateResponse(422, ['success' => false, 'message' => 'incident_id is required.']);
    }

    $allowed = ['under_assessment', 'verified', 'dispatched', 'en_route', 'resolved', 'closed'];
    $status = $in['status'] ?? null;
    if ($status !== null && !in_array($status, $allowed, true)) {
        mdrrmoUpdateResponse(422, ['success' => false, 'message' => 'Invalid status.']);
    }

    $r = is_array($in['responder'] ?? null) ? $in['responder'] : [];
    $clean = static fn($v, int $n): string => mb_substr(trim((string) ($v ?? '')), 0, $n);
    $name = $clean($r['name'] ?? '', 120);
    $type = $clean($r['type'] ?? '', 60);
    $contact = $clean($r['contact'] ?? '', 60);
    $remarks = $clean($r['remarks'] ?? '', 1000);

    if ($status === null && $name === '' && $remarks === '') {
        mdrrmoUpdateResponse(422, ['success' => false, 'message' => 'Nothing to save.']);
    }

    $pdo->beginTransaction();

    $find = $pdo->prepare('SELECT 1 FROM public.emergency_incidents WHERE incident_id = :id FOR UPDATE');
    $find->execute([':id' => $id]);
    if (!$find->fetchColumn()) {
        $pdo->rollBack();
        mdrrmoUpdateResponse(404, ['success' => false, 'message' => 'Incident not found.']);
    }

    if ($status !== null) {
        $pdo->prepare('UPDATE public.emergency_incidents SET status = :s, updated_at = NOW() WHERE incident_id = :id')
            ->execute([':s' => $status, ':id' => $id]);
    }

    $pdo->prepare(
        'INSERT INTO public.incident_actions
            (incident_id, status, responder_name, responder_type, responder_contact, remarks)
         VALUES (:id, :s, :n, :t, :c, :r)'
    )->execute([
        ':id' => $id,
        ':s' => $status,
        ':n' => $name !== '' ? $name : null,
        ':t' => $type !== '' && $name !== '' ? $type : null,
        ':c' => $contact !== '' ? $contact : null,
        ':r' => $remarks !== '' ? $remarks : null,
    ]);

    $pdo->commit();
    mdrrmoUpdateResponse(200, ['success' => true, 'message' => 'Saved.', 'incident_id' => $id, 'status' => $status]);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('MDRRMO update-status API error: ' . $e->getMessage());
    mdrrmoUpdateResponse(500, ['success' => false, 'message' => 'Unable to save the update.']);
}
