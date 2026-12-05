<?php declare(strict_types=1);
/**
 * clear_media_files.php — Deletes all audio, video, and thumbnail objects via MediaStorageService
 * Admin-only endpoint for wiping media from storage (does NOT touch the database)
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Production\Api\Services\MediaStorageService;

/** ---- Access Gate: allow only Basic-Auth user 'admin' ---- */
$user = $_SERVER['PHP_AUTH_USER']
     ?? $_SERVER['REMOTE_USER']
     ?? $_SERVER['REDIRECT_REMOTE_USER']
     ?? null;

if ($user !== 'admin') {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Forbidden', 'message' => 'Admin access required']);
    exit;
}

/** ---- Only accept POST requests ---- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    header('Allow: POST');
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed', 'message' => 'Only POST requests are accepted']);
    exit;
}

/** ---- Delete media objects via MediaStorageService (local disk or Blob) ---- */
$targets = [
    'audio'      => 'audio',
    'video'      => 'video',
    'thumbnails' => 'video/thumbnails',
];

$counts = [];
$errors = [];

try {
    $storage = MediaStorageService::make();
} catch (Throwable $e) {
    error_log('clear_media_files.php: storage init failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Storage Unavailable', 'message' => 'Media storage is not configured']);
    exit;
}

error_log('clear_media_files.php: Starting deletion across ' . count($targets) . ' media type(s)');

foreach ($targets as $label => $type) {
    $counts[$label . '_files_deleted'] = 0;
    $prefix = $type . '/';

    try {
        $keys = $storage->list($type);
    } catch (Throwable $e) {
        $errors[] = 'Failed to list ' . $label;
        error_log('clear_media_files.php: list failed for ' . $label . ': ' . $e->getMessage());
        continue;
    }

    foreach ($keys as $key) {
        $name = substr($key, strlen($prefix));
        // Blob listing is recursive: thumbnails are cleared under their own type
        if ($name === '' || str_contains($name, '/')) {
            continue;
        }
        try {
            $storage->delete($type, $name);
            $counts[$label . '_files_deleted']++;
        } catch (Throwable $e) {
            $errors[] = 'Failed to delete: ' . $name . ' (' . $label . ')';
            error_log('clear_media_files.php: delete failed for ' . $key . ': ' . $e->getMessage());
        }
    }

    error_log('clear_media_files.php: ' . $label . ' — deleted ' . $counts[$label . '_files_deleted'] . ' file(s)');
}

$total = array_sum($counts);
error_log('clear_media_files.php: Complete — ' . $total . ' total file(s) deleted, ' . count($errors) . ' error(s)');

/** ---- Send response ---- */
http_response_code(200);
header('Content-Type: application/json');
echo json_encode(array_merge(
    ['success' => empty($errors), 'total_deleted' => $total],
    $counts,
    ['errors' => $errors]
));
