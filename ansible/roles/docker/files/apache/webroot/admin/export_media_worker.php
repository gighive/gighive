<?php declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$jobId = '';
foreach ($argv as $arg) {
    if (str_starts_with((string)$arg, '--job_id=')) {
        $jobId = substr((string)$arg, strlen('--job_id='));
    }
}
if ($jobId === '' || !preg_match('/^[a-f0-9]{16}$/', $jobId)) {
    fwrite(STDERR, "export_media_worker: invalid or missing --job_id\n");
    exit(1);
}

$jobDir       = sys_get_temp_dir() . '/gighive_export_' . $jobId . '/';
$filelistPath = $jobDir . 'filelist.json';
$jsonPath     = $jobDir . 'status.json';
$archivePath   = $jobDir . 'archive.tar.gz';
$audioListPath = $jobDir . 'audio_files.txt';
$videoListPath = $jobDir . 'video_files.txt';

if (!is_dir($jobDir)) {
    fwrite(STDERR, "export_media_worker: job directory not found: $jobDir\n");
    exit(1);
}

require_once __DIR__ . '/admin_media_lib.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use Production\Api\Services\MediaStorageService;

$stageDir = $jobDir . 'stage/';

try {
    set_time_limit(0);

    if (!is_file($filelistPath)) {
        throw new RuntimeException('filelist.json not found');
    }
    $rows = json_decode((string)file_get_contents($filelistPath), true);
    @unlink($filelistPath);

    if (!is_array($rows)) {
        throw new RuntimeException('Invalid filelist.json content');
    }

    // tar reads from local directories. Local mode (standard layout): the media dirs
    // themselves. Otherwise each file is downloaded into $stageDir first.
    $storage  = MediaStorageService::make();
    $audioDir = $storage->localDirectory('audio');
    $videoDir = $storage->localDirectory('video');
    $staged   = $audioDir === null || $videoDir === null
        || $storage->localDirectory('video/thumbnails') !== $videoDir . '/thumbnails';
    if ($staged) {
        $audioDir = $stageDir . 'audio';
        $videoDir = $stageDir . 'video';
        foreach ([$audioDir, $videoDir . '/thumbnails'] as $d) {
            if (!is_dir($d) && !mkdir($d, 0700, true)) {
                throw new RuntimeException('Cannot create staging directory');
            }
        }
    }
    $fetch = static function (string $type, string $name, string $dest) use ($storage, $staged): void {
        if ($staged) {
            $storage->download($type, $name, $dest);
        }
    };

    $skipped        = 0;
    $bytesAdded    = 0;
    $audioFiles    = [];
    $videoFiles    = [];
    $thumbnailFiles = [];
    $fileSizeMap   = [];

    foreach ($rows as $row) {
        $type = (string)($row['file_type']       ?? '');
        $sha  = trim((string)($row['checksum_sha256'] ?? ''));
        $ext  = strtolower(trim((string)($row['file_ext'] ?? '')));

        if ($sha === '' || preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1) {
            $skipped++;
            continue;
        }

        $dir = match ($type) {
            'audio' => $audioDir,
            'video' => $videoDir,
            default => null,
        };
        if ($dir === null) {
            $skipped++;
            continue;
        }

        $sha      = strtolower($sha);
        $filename = $ext !== '' ? ($sha . '.' . $ext) : $sha;
        $meta     = preg_match('/^[a-f0-9]{64}(\.[a-z0-9]{1,10})?$/', $filename) === 1
            ? $storage->getMeta($type, $filename)
            : null;
        if ($meta === null) {
            $skipped++;
            continue;
        }
        $fetch($type, $filename, $dir . '/' . $filename);

        $fileSize = $meta->size;
        if ($type === 'audio') {
            $audioFiles[]          = $filename;
            $fileSizeMap[$filename] = $fileSize;
        } else {
            $videoFiles[]          = $filename;
            $fileSizeMap[$filename] = $fileSize;
            $thumbRel  = 'thumbnails/' . $sha . '.png';
            $thumbMeta = $storage->getMeta('video/thumbnails', $sha . '.png');
            if ($thumbMeta !== null) {
                $fetch('video/thumbnails', $sha . '.png', $videoDir . '/' . $thumbRel);
                $thumbSize              = $thumbMeta->size;
                $thumbnailFiles[]       = $thumbRel;
                $fileSizeMap[$thumbRel] = $thumbSize;
                $bytesAdded            += $thumbSize;
            }
        }
        $bytesAdded += $fileSize;
    }

    $mediaAdded = count($audioFiles) + count($videoFiles);
    $thumbAdded = count($thumbnailFiles);
    $added      = $mediaAdded + $thumbAdded;

    // Zero-file guard — must check before calling tar
    if ($added === 0) {
        writeJobStatus($jsonPath, [
            'success'       => true,
            'job_id'        => $jobId,
            'state'         => 'error',
            'error_message' => 'No exportable files found on disk',
            'steps'         => [
                ['name' => 'Build archive', 'status' => 'error',
                 'message' => 'No exportable files found on disk (skipped: ' . $skipped . ')'],
            ],
        ]);
        exit(1);
    }

    // Write flat filelists (bare filenames, one per line)
    if ($audioFiles !== []) {
        file_put_contents($audioListPath, implode("\n", $audioFiles) . "\n");
    }
    // Video list includes flat video entries + thumbnails/ relative paths
    $allVideoEntries = array_merge($videoFiles, $thumbnailFiles);
    if ($allVideoEntries !== []) {
        file_put_contents($videoListPath, implode("\n", $allVideoEntries) . "\n");
    }

    // Build tar command — omit -C pair for any empty list
    $tarArgs = ['tar', '-czvf', $archivePath];
    if ($audioFiles !== []) {
        array_push($tarArgs, '-C', $audioDir, '--files-from', $audioListPath);
    }
    if ($allVideoEntries !== []) {
        array_push($tarArgs, '-C', $videoDir, '--files-from', $videoListPath);
    }

    // Option A progress: verbose stdout line = one file added; update status.json on every file
    $verboseCount   = 0;
    $bytesProcessed = 0;
    $result = runTar($tarArgs, null, [], static function (string $line) use (&$verboseCount, &$bytesProcessed, $added, $skipped, $bytesAdded, $fileSizeMap, $jsonPath, $jobId): void {
        if ($line === '') return;
        $verboseCount++;
        $bytesProcessed += $fileSizeMap[$line] ?? 0;
        writeJobStatus($jsonPath, [
            'success'     => true,
            'job_id'      => $jobId,
            'state'       => 'running',
            'updated_at'  => date('c'),
            'processed'   => $verboseCount,
            'total'       => $added,
            'added'       => $verboseCount,
            'skipped'     => $skipped,
            'bytes_added' => 0,
            'steps'       => [
                ['name' => 'Build archive', 'status' => 'running',
                 'message'  => $verboseCount . ' / ' . $added . ' files',
                 'progress' => ['processed' => $bytesProcessed, 'total' => $bytesAdded, 'unit' => 'bytes']],
            ],
        ]);
    });

    // Cleanup filelists and staged copies regardless of tar outcome
    @unlink($audioListPath);
    @unlink($videoListPath);
    removeExportStage($stageDir);

    if ($result['exit_code'] !== 0) {
        @unlink($archivePath);
        throw new RuntimeException('tar failed (exit ' . $result['exit_code'] . '): ' . trim($result['stderr']));
    }

    writeJobStatus($jsonPath, [
        'success'       => true,
        'job_id'        => $jobId,
        'state'         => 'done',
        'processed'     => $added,
        'total'         => $added,
        'added'         => $added,
        'skipped'       => $skipped,
        'bytes_added'   => $bytesAdded,
        'archive_bytes' => (int)filesize($archivePath),
        'completed_at'  => date('c'),
        'steps'         => [
            ['name' => 'Build archive', 'status' => 'ok',
             'message'  => $mediaAdded . ' media file(s)' . ($thumbAdded > 0 ? ' + ' . $thumbAdded . ' thumbnail(s)' : '') . ' written (' . $skipped . ' skipped)',
             'progress' => ['processed' => $added, 'total' => $added]],
        ],
    ]);

} catch (Throwable $e) {
    @unlink($archivePath);
    @unlink($audioListPath);
    @unlink($videoListPath);
    removeExportStage($stageDir);
    writeJobStatus($jsonPath, [
        'success'       => true,
        'job_id'        => $jobId,
        'state'         => 'error',
        'error_message' => $e->getMessage(),
        'steps'         => [
            ['name' => 'Build archive', 'status' => 'error',
             'message' => 'Worker error: ' . $e->getMessage()],
        ],
    ]);
    exit(1);
}

/** Remove the staging tree (audio/, video/, video/thumbnails/) under the job dir. */
function removeExportStage(string $stageDir): void
{
    foreach (['audio', 'video/thumbnails', 'video'] as $sub) {
        foreach (glob($stageDir . $sub . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($stageDir . $sub);
    }
    @rmdir($stageDir);
}
