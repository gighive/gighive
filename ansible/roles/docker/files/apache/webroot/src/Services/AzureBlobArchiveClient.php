<?php declare(strict_types=1);
namespace Production\Api\Services;

use RuntimeException;

/**
 * Archive objects under gighive-export/ (media export/import batches) in the media container.
 *
 * Those keys are outside MediaStorageService's audio/ video/ video/thumbnails/ namespace, so
 * admin export/import use this client for the archive side. Auth is Managed Identity
 * (AzureIdentityTokenCache), the same as AzureBlobMediaBackend; it replaces the SAS helpers.
 */
final class AzureBlobArchiveClient
{
    public const PREFIX = 'gighive-export/';

    private readonly AzureBlobMediaBackend $blobs;

    public function __construct(private readonly AzureBlobRestClient $rest)
    {
        $this->blobs = new AzureBlobMediaBackend($rest);
    }

    /** Null when AZURE_BLOB_ACCOUNT_NAME, AZURE_BLOB_CONTAINER or AZURE_IDENTITY_CLIENT_ID is unset. */
    public static function fromEnv(): ?self
    {
        $account   = (string)getenv('AZURE_BLOB_ACCOUNT_NAME');
        $container = (string)getenv('AZURE_BLOB_CONTAINER');
        $clientId  = (string)getenv('AZURE_IDENTITY_CLIENT_ID');
        if ($account === '' || $container === '' || $clientId === '') {
            return null;
        }
        return new self(new AzureBlobRestClient(
            account:            $account,
            container:          $container,
            tokenCache:         new AzureIdentityTokenCache($clientId),
            curlTimeoutSeconds: 60,
        ));
    }

    /** True for gighive-export/... keys or prefixes made of URL-safe path segments. */
    public static function isValidKey(string $key): bool
    {
        return str_starts_with($key, self::PREFIX)
            && preg_match('#^gighive-export(/[A-Za-z0-9._-]+)*/?$#', $key) === 1
            && !preg_match('#(^|/)\.{1,2}(/|$)#', $key);
    }

    /** Upload a local file (4 MiB blocks). */
    public function upload(string $key, string $localPath, string $mimeType = 'application/octet-stream'): void
    {
        $this->assertKey($key);
        $this->blobs->put($key, $localPath, $mimeType);
    }

    /** Download to $localPath; fails (and removes the file) when the size differs from $expectedSize. */
    public function download(string $key, string $localPath, ?int $expectedSize = null): void
    {
        $this->assertKey($key);
        $this->blobs->download($key, $localPath);
        clearstatcache(true, $localPath);
        if ($expectedSize !== null && (int)filesize($localPath) !== $expectedSize) {
            @unlink($localPath);
            throw new RuntimeException('Incomplete download for ' . basename($key));
        }
    }

    /**
     * All blobs under $prefix (follows NextMarker).
     *
     * @return list<array{blob_name: string, size: int}>
     */
    public function list(string $prefix): array
    {
        $this->assertKey($prefix);
        $rows   = [];
        $marker = '';
        do {
            $query = '?restype=container&comp=list&prefix=' . rawurlencode($prefix)
                . ($marker !== '' ? '&marker=' . rawurlencode($marker) : '');
            $result = $this->rest->curl('GET', $this->rest->blobUrl('', $query));
            if (!$result->isSuccess()) {
                throw new RuntimeException("Azure list failed for prefix '{$prefix}': HTTP {$result->status}");
            }

            $prev = libxml_use_internal_errors(true);
            $xml  = simplexml_load_string($result->body);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if ($xml === false) {
                throw new RuntimeException("Azure list returned invalid XML for prefix '{$prefix}'");
            }

            foreach ($xml->Blobs->Blob ?? [] as $blob) {
                $rows[] = [
                    'blob_name' => (string)$blob->Name,
                    'size'      => (int)(string)$blob->Properties->{'Content-Length'},
                ];
            }
            $marker = (string)($xml->NextMarker ?? '');
        } while ($marker !== '');

        return $rows;
    }

    private function assertKey(string $key): void
    {
        if (!self::isValidKey($key)) {
            throw new \InvalidArgumentException("Not a gighive-export/ archive key: '{$key}'");
        }
    }
}
