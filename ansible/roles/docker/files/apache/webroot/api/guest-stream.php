<?php declare(strict_types=1);
header('Cache-Control: no-store');

require_once __DIR__ . '/../vendor/autoload.php';

use Production\Api\Infrastructure\Database;
use Production\Api\Services\GuestCredentialResolver;
use Production\Api\Services\MediaStorageService;

$nonce = $_GET['nonce'] ?? '';
if (preg_match('/^[A-Za-z0-9_\-]{30,43}$/', $nonce) !== 1) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'invalid nonce']);
    exit;
}

$jobId = isset($_GET['job_id']) ? filter_var($_GET['job_id'], FILTER_VALIDATE_INT) : false;
if ($jobId === false || $jobId <= 0) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'invalid job_id']);
    exit;
}

try {
    $pdo = Database::createFromEnv();
} catch (\Throwable $e) {
    http_response_code(500);
    exit;
}

// Step 1: resolve guest credentials via shared helper (nonce path + raw-token fallback)
$resolver = new GuestCredentialResolver($pdo);
try {
    $result = $resolver->resolveNonceOrToken($nonce);
} catch (\PDOException $e) {
    http_response_code(500);
    exit;
}
if ($result === false) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Forbidden']);
    exit;
}
$eventId = (int)$result['event_id'];
try {
    $tokenExpiry = new \DateTime($result['expires_at']);
    $now         = new \DateTime('now');
    if ($tokenExpiry <= $now) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'gallery expired']);
        exit;
    }
} catch (\Exception $e) {
    http_response_code(500);
    exit;
}

try {
    // Step 2: resolve file_relpath for the requested job, verifying it belongs to the same event
    // and is approved
    $stmt = $pdo->prepare(
        'SELECT j.file_relpath
         FROM upload_jobs j
         JOIN anon_upload_attributions a ON a.upload_job_id = j.job_id
         JOIN event_upload_tokens t ON t.token_id = a.token_id
         WHERE j.id = ? AND t.event_id = ? AND j.moderation_status = \'approved\' AND j.guest_deleted = 0'
    );
    $stmt->execute([$jobId, $eventId]);
    $videoRow = $stmt->fetch(\PDO::FETCH_ASSOC);
} catch (\PDOException $e) {
    http_response_code(500);
    exit;
}

if ($videoRow === false) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'video not found']);
    exit;
}

$fileRelpath = (string)$videoRow['file_relpath'];

// file_relpath is '{type}/{sha256}.{ext}' — split into a storage type + key and
// validate both before touching storage (same rules as media-stream.php).
if (preg_match('#^(audio|video)/([a-f0-9]{64}\.[a-z0-9]{2,5})$#', $fileRelpath, $m) !== 1) {
    http_response_code(500);
    exit;
}
$type = $m[1];
$key  = $m[2];

$storage = MediaStorageService::make();

try {
    $meta = $storage->getMeta($type, $key);
} catch (\RuntimeException $e) {
    http_response_code(503);
    exit;
}

if ($meta === null) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'file not found']);
    exit;
}

$start   = 0;
$end     = $meta->size - 1;
$isRange = false;

$rangeHeader = $_SERVER['HTTP_RANGE'] ?? null;
if ($rangeHeader !== null && preg_match('/^bytes=(\d+)-(\d*)$/', $rangeHeader, $rm) === 1) {
    $start = (int)$rm[1];
    $end   = $rm[2] !== '' ? min((int)$rm[2], $meta->size - 1) : $meta->size - 1;
    if ($start > $end || $start >= $meta->size) {
        http_response_code(416);
        header('Content-Range: bytes */' . $meta->size);
        exit;
    }
    $isRange = true;
}

header('Content-Type: '   . $meta->contentType);
header('Content-Length: ' . ($end - $start + 1));
header('Accept-Ranges: bytes');
header('ETag: "'          . $meta->etag . '"');

if ($isRange) {
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $meta->size);
} else {
    http_response_code(200);
}

try {
    $storage->streamRange($type, $key, $start, $end);
} catch (\RuntimeException $e) {
    error_log('[guest-stream] streamRange failed for ' . $type . '/' . $key . ': ' . $e->getMessage());
}
