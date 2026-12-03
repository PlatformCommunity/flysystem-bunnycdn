<?php

namespace PlatformCommunity\Flysystem\BunnyCDN;

use DateTimeInterface;
use Exception;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use League\Flysystem\CalculateChecksumFromStream;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\InvalidVisibilityProvided;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use League\Flysystem\UrlGeneration\TemporaryUrlGenerator;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use PlatformCommunity\Flysystem\BunnyCDN\Exceptions\NotFoundException;
use RuntimeException;
use TypeError;

class BunnyCDNAdapter implements ChecksumProvider, FilesystemAdapter, PublicUrlGenerator, TemporaryUrlGenerator
{
    use CalculateChecksumFromStream;

    public const TOKEN_AUTH_SCHEME_LEGACY = 'legacy';

    public const TOKEN_AUTH_SCHEME_HS256 = 'hs256';

    /**
     * Per-call options that control token signing rather than being added to the URL.
     */
    private const TOKEN_OPTIONS = ['userIp', 'tokenPath', 'tokenIgnoreParams'];

    private string $token_auth_key = '';

    private string $token_auth_scheme = self::TOKEN_AUTH_SCHEME_LEGACY;

    /**
     * @param  string  $root  Path prefix all operations are scoped to. This is the
     *                        storage-zone equivalent of the S3 adapter's "root" config.
     */
    public function __construct(
        private BunnyCDNClient $client,
        private string $pullzone_url = '',
        private string $root = '',
    ) {
        $this->root = rtrim(Util::normalizePath($this->root), '/');
    }

    /**
     * Set the token auth key for generating temporaryUrls.
     */
    public function setTokenAuthKey(string $tokenAuthKey): BunnyCDNAdapter
    {
        $this->token_auth_key = $tokenAuthKey;

        return $this;
    }

    /**
     * Set the token authentication scheme used for temporaryUrls: 'legacy' (SHA256, the default) or 'hs256'.
     *
     * @see https://bunny.net/docs/cdn/security/token-authentication/advanced
     */
    public function setTokenAuthScheme(string $scheme): BunnyCDNAdapter
    {
        if (! \in_array($scheme, [self::TOKEN_AUTH_SCHEME_LEGACY, self::TOKEN_AUTH_SCHEME_HS256], true)) {
            throw new \InvalidArgumentException("Unsupported BunnyCDN token auth scheme [{$scheme}], expected 'legacy' or 'hs256'.");
        }

        $this->token_auth_scheme = $scheme;

        return $this;
    }

    /**
     * Prefix a logical (Flysystem-relative) path with the configured root.
     */
    private function resolvePath(string $path): string
    {
        return rtrim(Util::normalizePath($this->root.'/'.$path), '/');
    }

    public function copy($source, $destination, Config $config): void
    {
        try {
            $sourceLength = \strlen($source);

            foreach ($this->getFiles($source) as $file) {
                $this->copyFile($file, $destination.\substr($file, $sourceLength), $config);
            }
        } catch (UnableToReadFile|UnableToWriteFile $exception) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $exception);
        }
    }

    public function write($path, $contents, Config $config): void
    {
        try {
            $this->client->upload($this->resolvePath($path), $contents);
            // @codeCoverageIgnoreStart
        } catch (Exceptions\BunnyCDNException $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage());
        }
        // @codeCoverageIgnoreEnd
    }

    public function read($path): string
    {
        try {
            return $this->client->download($this->resolvePath($path));
            // @codeCoverageIgnoreStart
        } catch (Exceptions\BunnyCDNException $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }
        // @codeCoverageIgnoreEnd
    }

    public function listContents(string $path, bool $deep): iterable
    {
        try {
            $entries = $this->client->list($this->resolvePath($path));
            // @codeCoverageIgnoreStart
        } catch (Exceptions\BunnyCDNException $e) {
            throw UnableToRetrieveMetadata::create($path, 'folder', $e->getMessage());
        }
        // @codeCoverageIgnoreEnd

        foreach ($entries as $item) {
            $content = $this->normalizeObject($item);
            yield $content;

            if ($deep && $content instanceof DirectoryAttributes) {
                foreach ($this->listContents($content->path(), $deep) as $deepItem) {
                    yield $deepItem;
                }
            }
        }
    }

    protected function normalizeObject(array $bunny_file_array): StorageAttributes
    {
        $normalised_path = Util::normalizePath(
            Util::replaceFirst(
                $bunny_file_array['StorageZoneName'].'/',
                '/',
                $bunny_file_array['Path'].$bunny_file_array['ObjectName']
            )
        );

        if ($this->root !== '' && str_starts_with($normalised_path, $this->root.'/')) {
            $normalised_path = substr($normalised_path, strlen($this->root) + 1);
        }

        return match ((bool) $bunny_file_array['IsDirectory']) {
            true => new DirectoryAttributes(
                $normalised_path
            ),
            false => new FileAttributes(
                $normalised_path,
                $bunny_file_array['Length'],
                Visibility::PUBLIC,
                self::parse_bunny_timestamp($bunny_file_array['LastChanged']),
                $bunny_file_array['ContentType'] ?: $this->detectMimeType($bunny_file_array['Path'].$bunny_file_array['ObjectName']),
                $this->extractExtraMetadata($bunny_file_array)
            )
        };
    }

    private function extractExtraMetadata(array $bunny_file_array): array
    {
        return [
            'type' => $bunny_file_array['IsDirectory'] ? 'dir' : 'file',
            'dirname' => Util::splitPathIntoDirectoryAndFile($bunny_file_array['Path'])['dir'],
            'guid' => $bunny_file_array['Guid'],
            'object_name' => $bunny_file_array['ObjectName'],
            'timestamp' => self::parse_bunny_timestamp($bunny_file_array['LastChanged']),
            'server_id' => $bunny_file_array['ServerId'],
            'user_id' => $bunny_file_array['UserId'],
            'date_created' => $bunny_file_array['DateCreated'],
            'storage_zone_name' => $bunny_file_array['StorageZoneName'],
            'storage_zone_id' => $bunny_file_array['StorageZoneId'],
            'checksum' => $bunny_file_array['Checksum'],
            'replicated_zones' => $bunny_file_array['ReplicatedZones'],
        ];
    }

    /**
     * Detects the mime type from the provided file path
     */
    public function detectMimeType(string $path): string
    {
        try {
            $detector = new FinfoMimeTypeDetector;
            $mimeType = $detector->detectMimeTypeFromPath($path);

            if (! $mimeType) {
                return $detector->detectMimeTypeFromBuffer(stream_get_contents($this->readStream($path), 80));
            }

            return $mimeType;
        } catch (Exception) {
            return '';
        }
    }

    public function writeStream($path, $contents, Config $config): void
    {
        $this->write($path, $contents, $config);
    }

    /**
     * @param  WriteBatchFile[]  $writeBatches
     */
    public function writeBatch(array $writeBatches, Config $config): void
    {
        $concurrency = (int) $config->get('concurrency', 50);

        foreach (\array_chunk($writeBatches, $concurrency) as $batch) {
            $paths = \array_map(
                fn (WriteBatchFile $file) => $this->resolvePath($file->targetPath),
                $batch
            );
            $logicalPaths = \array_map(
                fn (WriteBatchFile $file) => $file->targetPath,
                $batch
            );

            $requests = function () use ($batch, $paths) {
                foreach ($paths as $index => $path) {
                    yield $this->client->getUploadRequest($path, \file_get_contents($batch[$index]->localPath));
                }
            };

            $pool = new Pool($this->client->guzzleClient, $requests(), [
                'concurrency' => $concurrency,
                'rejected' => function (RequestException|RuntimeException $reason, int $index) use ($logicalPaths) {
                    throw UnableToWriteFile::atLocation($logicalPaths[$index] ?? (string) $index, $reason->getMessage());
                },
            ]);

            $pool->promise()->wait();
        }
    }

    /**
     * @return resource
     *
     * @throws UnableToReadFile
     */
    public function readStream($path)
    {
        try {
            return $this->client->stream($this->resolvePath($path));
            // @codeCoverageIgnoreStart
        } catch (Exceptions\BunnyCDNException|NotFoundException $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * @throws UnableToDeleteDirectory
     * @throws FilesystemException
     */
    public function deleteDirectory(string $path): void
    {
        $resolvedPath = $this->resolvePath($path);

        if ($resolvedPath === '') {
            throw UnableToDeleteDirectory::atLocation($path, 'Deletion of the storage zone root is not allowed.');
        }

        try {
            $this->client->delete(
                rtrim($resolvedPath, '/').'/'
            );
            // @codeCoverageIgnoreStart
        } catch (NotFoundException) {
            // nth
        } catch (Exceptions\BunnyCDNException $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage());
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * @throws UnableToCreateDirectory
     * @throws FilesystemException
     */
    public function createDirectory(string $path, Config $config): void
    {
        try {
            $this->client->make_directory($this->resolvePath($path));
            // @codeCoverageIgnoreStart
        } catch (Exceptions\BunnyCDNException $e) {
            // Lol apparently this is "idempotent" but there's an exception... Sure whatever..
            match ($e->getMessage()) {
                'Directory already exists' => '',
                default => throw UnableToCreateDirectory::atLocation($path, $e->getMessage())
            };
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * @throws InvalidVisibilityProvided
     * @throws FilesystemException
     */
    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'BunnyCDN does not support visibility');
    }

    /**
     * @throws UnableToRetrieveMetadata
     */
    public function visibility(string $path): FileAttributes
    {
        try {
            return new FileAttributes($this->getObject($path)->path(), null, $this->pullzone_url ? 'public' : 'private');
        } catch (UnableToReadFile|TypeError $e) {
            throw new UnableToRetrieveMetadata($e->getMessage());
        }
    }

    /**
     * @codeCoverageIgnore
     */
    public function mimeType(string $path): FileAttributes
    {
        try {
            $object = $this->getObject($path);

            if ($object instanceof DirectoryAttributes) {
                throw new TypeError;
            }

            /** @var FileAttributes $object */
            if (! $object->mimeType()) {
                $mimeType = $this->detectMimeType($path);

                if (! $mimeType || $mimeType === 'text/plain') { // Really not happy about this being required by Fly's Test case
                    throw new UnableToRetrieveMetadata('Unknown Mimetype');
                }

                return new FileAttributes(
                    $path,
                    null,
                    null,
                    null,
                    $mimeType
                );
            }

            return $object;
        } catch (UnableToReadFile $e) {
            throw new UnableToRetrieveMetadata($e->getMessage());
        } catch (TypeError) {
            throw new UnableToRetrieveMetadata('Cannot retrieve mimeType of folder');
        }
    }

    protected function getObject(string $path = ''): StorageAttributes
    {
        $directory = pathinfo($path, PATHINFO_DIRNAME);
        $list = (new DirectoryListing($this->listContents($directory, false)))
            ->filter(function (StorageAttributes $item) use ($path) {
                return Util::normalizePath($item->path()) === $path;
            })->toArray();

        if (count($list) === 1) {
            return $list[0];
        }

        if (count($list) > 1) {
            // @codeCoverageIgnoreStart
            throw UnableToReadFile::fromLocation($path, 'More than one file was returned for path:"'.$path.'", contact package author.');
            // @codeCoverageIgnoreEnd
        }

        throw UnableToReadFile::fromLocation($path, 'Error 404:"'.$path.'"');
    }

    public function lastModified(string $path): FileAttributes
    {
        try {
            $object = $this->getObject($path);
        } catch (UnableToReadFile $e) {
            throw new UnableToRetrieveMetadata($e->getMessage());
        }

        if (! $object instanceof FileAttributes) {
            throw new UnableToRetrieveMetadata('Last Modified only accepts files as parameters, not directories');
        }

        return $object;
    }

    public function fileSize(string $path): FileAttributes
    {
        try {
            $object = $this->getObject($path);
        } catch (UnableToReadFile $e) {
            throw new UnableToRetrieveMetadata($e->getMessage());
        }

        if (! $object instanceof FileAttributes) {
            throw new UnableToRetrieveMetadata('Cannot retrieve size of folder');
        }

        return $object;
    }

    /**
     * @throws UnableToMoveFile
     * @throws FilesystemException
     */
    public function move(string $source, string $destination, Config $config): void
    {
        if ($source === $destination) {
            return;
        }

        try {
            /** @var array<string> $files */
            $files = iterator_to_array($this->getFiles($source));

            $sourceLength = \strlen($source);

            foreach ($files as $file) {
                $this->moveFile($file, $destination.\substr($file, $sourceLength), $config);
            }
        } catch (UnableToReadFile $e) {
            throw new UnableToMoveFile($e->getMessage());
        }
    }

    private function getFiles(string $source): iterable
    {
        $contents = iterator_to_array($this->listContents($source, true));

        if (\count($contents) === 0) {
            yield $source;

            return;
        }

        /** @var StorageAttributes $entry */
        foreach ($contents as $entry) {
            if ($entry->isFile() === false) {
                continue;
            }

            yield $entry->path();
        }
    }

    private function moveFile(string $source, string $destination, Config $config): void
    {
        $this->copyFile($source, $destination, $config);
        $this->delete($source);
    }

    private function copyFile(string $source, string $destination, Config $config): void
    {
        $this->write($destination, $this->read($source), $config);
    }

    public function delete($path): void
    {
        // if path is empty or ends with /, it's a directory.
        if (empty($path) || str_ends_with($path, '/')) {
            throw UnableToDeleteFile::atLocation($path, 'Deletion of directories prevented.');
        }

        try {
            $this->client->delete($this->resolvePath($path));
            // @codeCoverageIgnoreStart
        } catch (NotFoundException) {
            // nth
        } catch (Exceptions\BunnyCDNException $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * @throws UnableToCheckExistence
     */
    public function directoryExists(string $path): bool
    {
        return $this->exists(StorageAttributes::TYPE_DIRECTORY, $path);
    }

    public function fileExists(string $path): bool
    {
        return $this->exists(StorageAttributes::TYPE_FILE, $path);
    }

    public function checksum(string $path, Config $config): string
    {
        // for compatibility reasons, the default checksum algorithm is md5
        $algo = $config->get('checksum_algo', 'md5');

        if ($algo !== 'sha256') {
            return $this->calculateChecksumFromStream($path, $config);
        }

        try {
            $file = $this->getObject($path);
        } catch (UnableToReadFile $exception) {
            throw new UnableToProvideChecksum($exception->reason(), $path, $exception);
        }

        $metaData = $file->extraMetadata();

        if (empty($metaData['checksum']) || ! is_string($metaData['checksum'])) {
            throw new UnableToProvideChecksum('Checksum not available.', $path);
        }

        return \strtolower($metaData['checksum']);
    }

    /**
     * @deprecated use publicUrl instead
     *
     * @codeCoverageIgnore
     *
     * @noinspection PhpUnused
     */
    public function getUrl(string $path): string
    {
        return $this->publicUrl($path, new Config);
    }

    public function publicUrl(string $path, Config $config): string
    {
        if ($this->pullzone_url === '') {
            throw new RuntimeException('In order to get a visible URL for a BunnyCDN object, you must pass the "pullzone_url" parameter to the BunnyCDNAdapter.');
        }

        return rtrim($this->pullzone_url, '/').'/'.ltrim($this->resolvePath($path), '/');
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, Config $config): string
    {
        if ($this->token_auth_key === '') {
            throw new UnableToGenerateTemporaryUrl('In order to generate temporary URLs for a BunnyCDN object, you must call the `setTokenAuthKey` method on the BunnyCDNAdapter.', $path);
        }

        // convert our expiration to a unix timestamp
        $expiration = $expiresAt->getTimestamp();

        if ($this->token_auth_scheme === self::TOKEN_AUTH_SCHEME_HS256) {
            return $this->hs256TemporaryUrl($path, $expiration, $config);
        }

        foreach (self::TOKEN_OPTIONS as $option) {
            if ($config->get($option) !== null) {
                throw new UnableToGenerateTemporaryUrl("The `{$option}` option needs the hs256 token auth scheme, see `setTokenAuthScheme`.", $path);
            }
        }

        // extract elements from our path
        $parts = parse_url($path);
        $path = str_starts_with($parts['path'], '/') ? $path : '/'.$path;

        // scope the URL to the configured root, unless a fully qualified URL was passed
        if ($this->root !== '' && ! filter_var($path, FILTER_VALIDATE_URL)) {
            $path = '/'.$this->root.$path;
        }

        // extract our query params
        parse_str($parts['query'] ?? '', $params);

        // check if we are passing additional query parameters
        if (($queryParams = $config->get('withQueryParams')) && is_array($queryParams)) {
            $params = array_merge($params, $queryParams);
        }

        ksort($params);

        // concatenate all of our data
        return $this->pullzone_url.$path
            .(str_contains($path, '?') ? '&' : '?')
            .'token='.$this->buildSigningKey($path, $expiration, $params)
            .'&expires='.$expiration
            .($params ? '&'.http_build_query($params) : null);
    }

    /**
     * Laravel-compatible temporary URL generation.
     *
     * Laravel's FilesystemAdapter only calls this method if the underlying
     * adapter implements it, so `Storage::disk('bunnycdn')->temporaryUrl()`
     * will now work out of the box.
     *
     * @param  DateTimeInterface|int  $expiration  DateTime instance, or minutes from now
     * @param  array<string, mixed>  $options  Additional query parameters to sign into the URL
     */
    public function getTemporaryUrl(string $path, DateTimeInterface|int $expiration, array $options = []): string
    {
        $expiresAt = $expiration instanceof DateTimeInterface
            ? $expiration
            : (new \DateTimeImmutable('now'))->modify('+'.(int) $expiration.' minutes');

        // token options control signing, everything else is a query parameter
        $tokenOptions = array_intersect_key($options, array_flip(self::TOKEN_OPTIONS));
        $queryParams = array_diff_key($options, $tokenOptions);

        return $this->temporaryUrl($path, $expiresAt, new Config(
            $tokenOptions + ($queryParams === [] ? [] : ['withQueryParams' => $queryParams])
        ));
    }

    /**
     * Sign a URL with Bunny's HS256 token authentication.
     *
     * token = "HS256-" + flags + base64url(HMAC-SHA256(key, signature_path + expires + user_ip + signing_data))
     *
     * Matches Bunny's reference signer: the IP is signed as packed bytes (IPv6 masked to its /64)
     * and is never added to the URL, and signing_data is the sorted params as raw key=value pairs.
     */
    private function hs256TemporaryUrl(string $path, int $expiration, Config $config): string
    {
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            throw new UnableToGenerateTemporaryUrl('HS256 temporary URLs need a path relative to the pull zone, not a full URL.', $path);
        }

        $parts = parse_url($path);
        $path = '/'.ltrim(($this->root !== '' ? $this->root.'/' : '').ltrim($parts['path'] ?? '', '/'), '/');

        parse_str($parts['query'] ?? '', $params);

        if (($queryParams = $config->get('withQueryParams')) && is_array($queryParams)) {
            $params = array_merge($params, $queryParams);
        }

        unset($params['token'], $params['expires']);

        if ($config->get('tokenIgnoreParams')) {
            $params['token_ignore_params'] = 'true';
        }

        $tokenPath = $config->get('tokenPath');

        if ($tokenPath !== null) {
            $params['token_path'] = (string) $tokenPath;
        }

        ksort($params);

        // with token_ignore_params, only token_* params are signed - the rest stay on the URL unsigned
        $signed = $config->get('tokenIgnoreParams')
            ? array_filter($params, fn ($key) => str_starts_with((string) $key, 'token_'), ARRAY_FILTER_USE_KEY)
            : $params;

        $signingData = implode('&', array_map(fn ($k, $v) => $k.'='.$v, array_keys($signed), $signed));

        $userIp = (string) $config->get('userIp', '');
        $ipBytes = $userIp === '' ? '' : $this->packUserIp($userIp, $path);

        $hash = hash_hmac('sha256', ($tokenPath ?? $path).$expiration.$ipBytes.$signingData, $this->token_auth_key, true);
        $token = 'HS256-'.($ipBytes === '' ? '' : '1-').str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($hash));

        return rtrim($this->pullzone_url, '/')
            .implode('/', array_map('rawurlencode', explode('/', $path)))
            .'?token='.$token
            .'&expires='.$expiration
            .($params ? '&'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
    }

    /**
     * Pack an IP for signing. IPv6 is masked to its /64, IPv4 is signed as given,
     * so signing a network address such as 203.0.113.0 locks the token to that /24.
     */
    private function packUserIp(string $userIp, string $path): string
    {
        $bytes = filter_var($userIp, FILTER_VALIDATE_IP) ? inet_pton($userIp) : false;

        if ($bytes === false) {
            throw new UnableToGenerateTemporaryUrl("Invalid userIp [{$userIp}].", $path);
        }

        return \strlen($bytes) === 16 ? substr($bytes, 0, 8).str_repeat("\0", 8) : $bytes;
    }

    private function buildSigningKey($path, int $expiration, array $params): string
    {
        // process our query params
        $query = implode('&', array_map(fn ($k, $v) => $k.'='.$v, array_keys($params), $params));

        // now generate and hash our payload
        $payload = $this->token_auth_key.$path.(string) $expiration.$query;
        $hash = hash('sha256', $payload, true);

        // sanitise and base64 encode it
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($hash));
    }

    private static function parse_bunny_timestamp(string $timestamp): int
    {
        $date = date_create_from_format('Y-m-d\TH:i:s.u', $timestamp)
            ?: date_create_from_format('Y-m-d\TH:i:s', $timestamp);

        return $date ? $date->getTimestamp() : 0;
    }

    private function exists(string $type, string $path): bool
    {
        $list = new DirectoryListing($this->listContents(
            Util::splitPathIntoDirectoryAndFile($path)['dir'],
            false
        ));

        $count = $list->filter(function (StorageAttributes $item) use ($path, $type) {
            return $item->type() === $type && Util::normalizePath($item->path()) === Util::normalizePath($path);
        })->toArray();

        return (bool) count($count);
    }
}
