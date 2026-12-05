<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$jobId    = '';
$orgLabel = 'all';
foreach ($argv as $arg) {
    if (str_starts_with((string)$arg, '--job_id=')) {
        $jobId = substr((string)$arg, strlen('--job_id='));
    }
    if (str_starts_with((string)$arg, '--org=')) {
        $raw      = substr((string)$arg, strlen('--org='));
        $orgLabel = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $raw) ?: 'all';
    }
}
if ($jobId === '' || !preg_match('/^[a-f0-9]{16}$/', $jobId)) {
    fwrite(STDERR, "export_media_worker_azure: invalid or missing --job_id\n");
    exit(1);
}

$jobDir       = sys_get_temp_dir() . '/gighive_export_' . $jobId . '/';
$filelistPath = $jobDir . 'filelist.json';
$jsonPath     = $jobDir . 'status.json';

if (!is_dir($jobDir)) {
    fwrite(STDERR, "export_media_worker_azure: job directory not found: $jobDir\n");
    exit(1);
}

require_once __DIR__ . '/admin_media_lib.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use Production\Api\Services\AzureBlobArchiveClient;
use Production\Api\Services\MediaStorageService;

try {
    set_time_limit(0);

    $archive = AzureBlobArchiveClient::fromEnv();
    if ($archive === null) {
        writeJobStatus($jsonPath, [
            'success'       => true,
            'job_id'        => $jobId,
            'state'         => 'error',
            'error_message' => 'Azure credentials not configured',
            'steps'         => [
                ['name' => 'Upload to Azure', 'status' => 'error',
                 'message' => 'Azure credentials missing from environment'],
            ],
        ]);
        exit(1);
    }

    if (!is_file($filelistPath)) {
        throw new RuntimeException('filelist.json not found');
    }
    $rows = json_decode((string)file_get_contents($filelistPath), true);
    @unlink($filelistPath);
    if (!is_array($rows)) {
        throw new RuntimeException('Invalid filelist.json content');
    }

    $storage      = MediaStorageService::make();
    $rowCount     = count($rows);
    $batchPrefix  = date('Ymd-His') . '/' . $orgLabel;
    $fileUploaded = 0;
    $allUploaded  = 0;
    $skipped      = 0;

    foreach ($rows as $row) {
        $type = (string)($row['file_type']         ?? '');
        $sha  = trim((string)($row['checksum_sha256'] ?? ''));
        $ext  = strtolower(trim((string)($row['file_ext'] ?? '')));

        if ($sha === '' || preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1) {
            $skipped++;
            continue;
        }
        if ($type !== 'audio' && $type !== 'video') {
            $skipped++;
            continue;
        }

        $sha          = strtolower($sha);
        $baseFilename = $ext !== '' ? ($sha . '.' . $ext) : $sha;
        if (preg_match('/^[a-f0-9]{64}(\.[a-z0-9]{1,10})?$/', $baseFilename) !== 1
            || !$storage->exists($type, $baseFilename)) {
            $skipped++;
            continue;
        }

        $blobPath = AzureBlobArchiveClient::PREFIX . $batchPrefix . '/' . $type . '/' . $baseFilename;
        exportObjectToArchive($storage, $archive, $type, $baseFilename, $blobPath, $jobDir);
        $fileUploaded++;
        $allUploaded++;

        if ($type === 'video') {
            $thumbFilename = $sha . '.png';
            if ($storage->exists('video/thumbnails', $thumbFilename)) {
                $thumbBlobPath = AzureBlobArchiveClient::PREFIX . $batchPrefix . '/video/thumbnails/' . $thumbFilename;
                exportObjectToArchive($storage, $archive, 'video/thumbnails', $thumbFilename, $thumbBlobPath, $jobDir);
                $allUploaded++;
            }
        }

        writeJobStatus($jsonPath, [
            'success'     => true,
            'job_id'      => $jobId,
            'state'       => 'running',
            'updated_at'  => date('c'),
            'processed'   => $fileUploaded,
            'total'       => $rowCount,
            'added'       => $fileUploaded,
            'skipped'     => $skipped,
            'steps'       => [
                ['name' => 'Upload to Azure', 'status' => 'running',
                 'message'  => $fileUploaded . ' / ' . $rowCount . ' uploaded',
                 'progress' => ['processed' => $fileUploaded, 'total' => $rowCount]],
            ],
        ]);
    }

    if ($allUploaded === 0) {
        writeJobStatus($jsonPath, [
            'success'       => true,
            'job_id'        => $jobId,
            'state'         => 'error',
            'error_message' => 'No exportable files found on disk',
            'steps'         => [
                ['name' => 'Upload to Azure', 'status' => 'error',
                 'message' => 'No exportable files found on disk (skipped: ' . $skipped . ')'],
            ],
        ]);
        exit(1);
    }

    $blobPrefixKey = AzureBlobArchiveClient::PREFIX . $batchPrefix . '/';
    writeJobStatus($jsonPath, [
        'success'      => true,
        'job_id'       => $jobId,
        'state'        => 'done',
        'processed'    => $fileUploaded,
        'total'        => $rowCount,
        'added'        => $allUploaded,
        'skipped'      => $skipped,
        'blob_prefix'  => $blobPrefixKey,
        'completed_at' => date('c'),
        'steps'        => [
            ['name' => 'Upload to Azure', 'status' => 'ok',
             'message'  => $allUploaded . ' file(s) uploaded (' . $skipped . ' skipped)',
             'progress' => ['processed' => $fileUploaded, 'total' => $rowCount]],
        ],
    ]);

} catch (Throwable $e) {
    writeJobStatus($jsonPath, [
        'success'       => true,
        'job_id'        => $jobId,
        'state'         => 'error',
        'error_message' => $e->getMessage(),
        'steps'         => [
            ['name' => 'Upload to Azure', 'status' => 'error',
             'message' => 'Worker error: ' . $e->getMessage()],
        ],
    ]);
    exit(1);
}

/**
 * Copy one media object to the archive. Local mode uploads straight from the media
 * directory; otherwise the object is staged under $jobDir first.
 */
function exportObjectToArchive(
    MediaStorageService $storage,
    AzureBlobArchiveClient $archive,
    string $type,
    string $name,
    string $blobPath,
    string $jobDir
): void {
    $localDir = $storage->localDirectory($type);
    if ($localDir !== null) {
        $archive->upload($blobPath, $localDir . '/' . $name);
        return;
    }
    $stage = $jobDir . 'stage_' . $name;
    try {
        $storage->download($type, $name, $stage);
        $archive->upload($blobPath, $stage);
    } finally {
        @unlink($stage);
    }
}
