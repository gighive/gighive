<?php
$user = $_SERVER['PHP_AUTH_USER']
    ?? $_SERVER['REMOTE_USER']
    ?? $_SERVER['REDIRECT_REMOTE_USER']
    ?? null;

if ($user !== 'admin') {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Admin access required']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$orgFilter  = isset($_POST['org_name'])  ? trim((string)$_POST['org_name'])  : '';
$typeFilter = isset($_POST['file_type']) ? trim((string)$_POST['file_type']) : 'all';
$mode       = isset($_POST['mode'])      ? trim((string)$_POST['mode'])      : 'build';
if (!in_array($typeFilter, ['all', 'audio', 'video'], true)) {
    $typeFilter = 'all';
}
if (!in_array($mode, ['prepare', 'build', 'start'], true)) {
    $mode = 'build';
}
$destination = isset($_POST['destination']) ? trim((string)$_POST['destination']) : 'local';
if (!in_array($destination, ['local', 'azure'], true)) {
    $destination = 'local';
}

require __DIR__ . '/../vendor/autoload.php';
use Production\Api\Infrastructure\Database;
use Production\Api\Services\MediaStorageService;

try {
    $pdo = Database::createFromEnv();
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'DB connection failed: ' . $e->getMessage()]);
    exit;
}

$sql = 'SELECT DISTINCT a.asset_id, a.checksum_sha256, a.file_type, a.file_ext, a.source_relpath'
     . ' FROM assets a'
     . ' JOIN event_items ei ON a.asset_id = ei.asset_id'
     . ' JOIN events e ON ei.event_id = e.event_id'
     . ' WHERE 1=1';
$params = [];

if ($orgFilter !== '') {
    $sql .= ' AND e.org_name = :org_name';
    $params[':org_name'] = $orgFilter;
}
if ($typeFilter === 'audio') {
    $sql .= " AND a.file_type = 'audio'";
} elseif ($typeFilter === 'video') {
    $sql .= " AND a.file_type = 'video'";
}

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Query failed: ' . $e->getMessage()]);
    exit;
}

if (!$rows) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'No matching records found in database']);
    exit;
}

try {
    $storage = MediaStorageService::make();
} catch (Throwable $e) {
    error_log('[export_media] storage init failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Media storage is not configured']);
    exit;
}

if ($mode === 'prepare') {
    if ($destination === 'azure') {
        $azAccount   = (string)getenv('AZURE_BLOB_ACCOUNT_NAME');
        $azContainer = (string)getenv('AZURE_BLOB_CONTAINER');
        $azSas       = (string)getenv('AZURE_BLOB_SAS_TOKEN');
        if ($azAccount === '' || $azContainer === '' || $azSas === '') {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Azure credentials not configured']);
            exit;
        }
    }
    $found      = 0;
    $skipped    = 0;
    $totalBytes = 0;
    foreach ($rows as $row) {
        $type = (string)($row['file_type'] ?? '');
        $sha  = trim((string)($row['checksum_sha256'] ?? ''));
        $ext  = strtolower(trim((string)($row['file_ext'] ?? '')));
        if ($sha === '' || preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1) { $skipped++; continue; }
        if ($type !== 'audio' && $type !== 'video') { $skipped++; continue; }
        $served = $ext !== '' ? ($sha . '.' . $ext) : $sha;
        $meta   = $storage->getMeta($type, $served);
        if ($meta !== null) {
            $found++;
            $totalBytes += $meta->size;
            if ($type === 'video') {
                $thumbMeta = $storage->getMeta('video/thumbnails', $sha . '.png');
                if ($thumbMeta !== null) {
                    $found++;
                    $totalBytes += $thumbMeta->size;
                }
            }
        } else {
            $skipped++;
        }
    }
    if ($found === 0) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'No media files found on disk for the matching records (skipped: ' . $skipped . ')']);
        exit;
    }
    // /tmp free-space guard — local destination only.
    // disk_free_space() returns false on failure; fail safe open (do not block if unavailable).
    if ($destination === 'local') {
        $tmpFree = disk_free_space(sys_get_temp_dir());
        if ($tmpFree !== false && (int)$tmpFree < $totalBytes) {
            http_response_code(507);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error'   => 'Insufficient server temp space: '
                           . round((int)$tmpFree / 1048576) . ' MB available, '
                           . round($totalBytes / 1048576) . ' MB required. '
                           . 'Use rsync or direct volume backup for this library size.',
            ]);
            exit;
        }
    }
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'count' => $found, 'skipped' => $skipped, 'total_bytes' => $totalBytes]);
    exit;
}

if ($mode === 'start') {
    // Filter to only rows whose file exists on disk — mirrors prepare mode logic exactly.
    // This ensures $total in the worker equals prepare's count and the worker has no expected skips.
    $filtered = [];
    foreach ($rows as $row) {
        $sha = trim((string)($row['checksum_sha256'] ?? ''));
        $ext = strtolower(trim((string)($row['file_ext'] ?? '')));
        $typ = (string)($row['file_type'] ?? '');
        if ($sha === '' || preg_match('/^[a-f0-9]{64}$/i', $sha) !== 1) continue;
        if ($typ !== 'audio' && $typ !== 'video') continue;
        $served = $ext !== '' ? ($sha . '.' . $ext) : $sha;
        if (!$storage->exists($typ, $served)) continue;
        $filtered[] = $row;
    }
    $rows = $filtered;

    if (empty($rows)) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'No media files found on disk for the matching records']);
        exit;
    }

    $jobId = bin2hex(random_bytes(8));

    // Allow-listed label: used in the filename and passed to the worker as --org.
    $labelPart = $orgFilter !== ''
        ? (preg_replace('/[^a-zA-Z0-9_\-]/', '_', $orgFilter) ?: 'all')
        : 'all';
    $typePart = $typeFilter !== 'all' ? '_' . $typeFilter : '';
    $filename = 'gighive_export_' . $labelPart . $typePart . '_' . date('Ymd_His') . '.tar.gz';

    if (!function_exists('exec')) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'exec() is disabled; background worker cannot be spawned']);
        exit;
    }

    if ($destination === 'local' && !function_exists('proc_open')) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'proc_open() is disabled; archive worker cannot run']);
        exit;
    }

    $jobDir = sys_get_temp_dir() . '/gighive_export_' . $jobId . '/';
    if (!mkdir($jobDir, 0700, true)) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Failed to create job directory']);
        exit;
    }

    if (file_put_contents($jobDir . 'filelist.json', json_encode($rows, JSON_UNESCAPED_SLASHES)) === false) {
        @rmdir($jobDir);
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Failed to write file list']);
        exit;
    }

    $total           = count($rows);
    $initialStepName = $destination === 'azure' ? 'Upload to Azure' : 'Build archive';
    $statusData = [
        'success'     => true,
        'job_id'      => $jobId,
        'state'       => 'running',
        'destination' => $destination,
        'updated_at'  => date('c'),
        'processed'   => 0,
        'total'       => $total,
        'added'       => 0,
        'skipped'     => 0,
        'bytes_added' => 0,
        'steps'       => [
            ['name' => $initialStepName, 'status' => 'running', 'message' => '0 / ' . $total . ' written', 'progress' => ['processed' => 0, 'total' => $total]],
        ],
    ];
    if ($destination === 'local') {
        $statusData['filename'] = $filename;
    }
    $initialStatus = json_encode($statusData, JSON_UNESCAPED_SLASHES);

    if (file_put_contents($jobDir . 'status.json', $initialStatus . "\n", LOCK_EX) === false) {
        @unlink($jobDir . 'filelist.json');
        @rmdir($jobDir);
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Failed to write initial status']);
        exit;
    }

    $workerScript = $destination === 'azure'
        ? __DIR__ . '/export_media_worker_azure.php'
        : __DIR__ . '/export_media_worker.php';
    $orgArg = $orgFilter !== '' ? ' --org=' . escapeshellarg($labelPart) : '';
    exec('php ' . escapeshellarg($workerScript)
        . ' --job_id=' . escapeshellarg($jobId)
        . $orgArg
        . ' >> ' . escapeshellarg($jobDir . 'worker.log') . ' 2>&1 &');

    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'job_id' => $jobId, 'total' => $total, 'destination' => $destination]);
    exit;
}

// build mode — deprecated
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['success' => false, 'error' => 'build mode is deprecated; use mode=start']);
exit;
