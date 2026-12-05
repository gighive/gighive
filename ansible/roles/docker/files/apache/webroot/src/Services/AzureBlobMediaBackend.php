<?php declare(strict_types=1);
namespace Production\Api\Services;

use Production\Api\Contracts\MediaStorageBackendInterface;
use Production\Api\Dto\MediaMetaDto;
use RuntimeException;

/**
 * Azure Blob Storage backend for MediaStorageService.
 *
 * All REST calls delegate to AzureBlobRestClient (auth headers, URL building,
 * cURL execution). This class contains only blob-level logic: PUT blob,
 * GET blob, HEAD blob, DELETE blob, List blobs with prefix.
 *
 * Key format: fully qualified blob key including prefix, e.g. 'audio/a3f2.mp3'.
 * The prefix (audio/, video/, video/thumbnails/) is applied by MediaStorageService
 * before passing the key here. This class never prepends anything.
 */
final class AzureBlobMediaBackend implements MediaStorageBackendInterface
{
    public function __construct(
        private readonly AzureBlobRestClient $rest,
    ) {}

    /** Block size for put(); each Put Block request stays well inside the REST client timeout. */
    private const BLOCK_SIZE = 4 * 1024 * 1024;

    /**
     * Upload a local file to Blob Storage as a block blob.
     * Sends the file as 4 MiB Put Block requests, then commits them with Put Block List,
     * so large files never depend on a single request finishing within the client timeout.
     */
    public function put(string $key, string $localPath, string $mimeType): void
    {
        $fh = fopen($localPath, 'rb');
        if ($fh === false) {
            throw new RuntimeException("Cannot open file for upload: {$localPath}");
        }

        $blockIds = [];
        try {
            while (!feof($fh)) {
                $data = fread($fh, self::BLOCK_SIZE);
                if ($data === false) {
                    throw new RuntimeException("Cannot read file for upload: {$localPath}");
                }
                if ($data === '') {
                    break;
                }
                $blockId = base64_encode(str_pad((string)count($blockIds), 6, '0', STR_PAD_LEFT));
                $result  = $this->rest->putBlock($key, $blockId, $data, $mimeType);
                if (!$result->isSuccess()) {
                    throw new RuntimeException(
                        "Azure Put Block failed for key '{$key}' block " . count($blockIds)
                        . ": HTTP {$result->status}. Body: " . substr($result->body, 0, 256)
                    );
                }
                $blockIds[] = $blockId;
            }
        } finally {
            fclose($fh);
        }

        $xml = '<?xml version="1.0" encoding="utf-8"?><BlockList>';
        foreach ($blockIds as $id) {
            $xml .= '<Latest>' . $id . '</Latest>';
        }
        $xml .= '</BlockList>';

        $result = $this->rest->putBlockList($key, $xml, $mimeType);
        if (!$result->isSuccess()) {
            throw new RuntimeException(
                "Azure Put Block List failed for key '{$key}': HTTP {$result->status}. Body: "
                . substr($result->body, 0, 256)
            );
        }
    }

    /**
     * Download the full blob to a local file via CURLOPT_FILE (no memory buffering).
     * Removes the partial file on failure.
     */
    public function download(string $key, string $localPath): void
    {
        $fh = fopen($localPath, 'wb');
        if ($fh === false) {
            throw new RuntimeException("Cannot open '{$localPath}' for download");
        }

        $ch = curl_init($this->rest->blobUrl($key));
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER       => $this->rest->authHeaders(),
            CURLOPT_FILE             => $fh,
            // No overall deadline (multi-GB videos); abort only a stalled transfer (< 1 KiB/s for 60 s)
            CURLOPT_TIMEOUT          => 0,
            CURLOPT_LOW_SPEED_LIMIT  => 1024,
            CURLOPT_LOW_SPEED_TIME   => 60,
            CURLOPT_CONNECTTIMEOUT   => 10,
            CURLOPT_FOLLOWLOCATION   => false,
            CURLOPT_FAILONERROR      => false,
        ]);

        $ok     = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);
        fclose($fh);

        if (!$ok || $err !== '' || $status !== 200) {
            @unlink($localPath);
            throw new RuntimeException(
                "Azure download failed for key '{$key}': HTTP {$status}" . ($err !== '' ? " ({$err})" : '')
            );
        }
    }

    /**
     * Stream the full blob body to PHP's output buffer.
     * Uses CURLOPT_WRITEFUNCTION to avoid buffering the entire blob in memory.
     */
    public function stream(string $key): void
    {
        $this->streamRange($key, 0, -1);
    }

    /**
     * Stream a byte range of the blob to PHP's output buffer.
     * $start and $end are both inclusive. Pass $end = -1 for full-file streaming.
     */
    public function streamRange(string $key, int $start, int $end): void
    {
        $url     = $this->rest->blobUrl($key);
        $headers = $this->rest->authHeaders();

        if ($end >= 0) {
            $headers[] = "Range: bytes={$start}-{$end}";
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk): int {
                echo $chunk;
                return strlen($chunk);
            },
            CURLOPT_TIMEOUT        => 300,  // large blobs on slow links
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_FAILONERROR    => false,
        ]);

        $ok     = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if (!$ok || $err !== '') {
            throw new RuntimeException("Azure stream failed for key '{$key}': {$err}");
        }

        if ($status !== 200 && $status !== 206) {
            throw new RuntimeException("Azure stream returned HTTP {$status} for key '{$key}'");
        }
    }

    /**
     * Return metadata for the blob via HEAD request, or null for 404.
     */
    public function getMeta(string $key): ?MediaMetaDto
    {
        $url    = $this->rest->blobUrl($key);
        $result = $this->rest->curl('HEAD', $url);

        if ($result->status === 404) {
            return null;
        }

        if (!$result->isSuccess()) {
            throw new RuntimeException(
                "Azure HEAD blob failed for key '{$key}': HTTP {$result->status}"
            );
        }

        $size        = (int)($result->headers['content-length'] ?? 0);
        $etag        = trim($result->headers['etag'] ?? '', '"');
        $contentType = $result->headers['content-type'] ?? 'application/octet-stream';

        return new MediaMetaDto(
            size:        $size,
            etag:        $etag,
            contentType: $contentType,
        );
    }

    /**
     * Delete a blob. No-op on 404.
     */
    public function delete(string $key): void
    {
        $url    = $this->rest->blobUrl($key);
        $result = $this->rest->curl('DELETE', $url);

        if ($result->status === 404) {
            return; // already gone — idempotent
        }

        if (!$result->isSuccess()) {
            throw new RuntimeException(
                "Azure DELETE blob failed for key '{$key}': HTTP {$result->status}"
            );
        }
    }

    /**
     * Return true if the blob exists.
     */
    public function exists(string $key): bool
    {
        return $this->getMeta($key) !== null;
    }

    /**
     * List blob keys with the given prefix using the Blob List REST API.
     * Returns fully-qualified keys (e.g. 'audio/a3f2.mp3').
     *
     * @return string[]
     */
    public function list(string $prefix): array
    {
        $keys   = [];
        $marker = '';

        // Azure returns at most 5000 blobs per page; follow NextMarker until exhausted.
        do {
            $query = '?restype=container&comp=list&prefix=' . urlencode($prefix);
            if ($marker !== '') {
                $query .= '&marker=' . urlencode($marker);
            }
            $result = $this->rest->curl('GET', $this->rest->blobUrl('', $query));

            if (!$result->isSuccess()) {
                throw new RuntimeException(
                    "Azure list blobs failed for prefix '{$prefix}': HTTP {$result->status}"
                );
            }

            if (preg_match_all('/<Name>([^<]+)<\/Name>/i', $result->body, $matches)) {
                array_push($keys, ...$matches[1]);
            }

            $marker = preg_match('/<NextMarker>([^<]+)<\/NextMarker>/i', $result->body, $m) ? $m[1] : '';
        } while ($marker !== '');

        return $keys;
    }
}
