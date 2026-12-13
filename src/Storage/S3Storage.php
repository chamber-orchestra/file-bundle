<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Storage;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;
use ChamberOrchestra\FileBundle\Exception\RuntimeException;
use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface;
use Symfony\Component\HttpFoundation\File\File;

readonly class S3Storage implements StorageInterface, VersionAwareStorageInterface
{
    private const int MAX_NAME_COLLISIONS = 5;

    private string $bucket;
    private ?string $uriPrefix;

    public function __construct(
        private S3Client $client,
        string $bucket,
        ?string $uriPrefix = null,
    ) {
        $this->bucket = $bucket;

        if (null === $uriPrefix) {
            $this->uriPrefix = null;
        } elseif (\str_contains($uriPrefix, '://')) {
            $this->uriPrefix = \rtrim($uriPrefix, '/');
        } else {
            $this->uriPrefix = '/'.\trim($uriPrefix, '/');
        }
    }

    public function upload(File $file, NamingStrategyInterface $namingStrategy, string $prefix = ''): string
    {
        $prefix = '' !== $prefix ? '/'.\trim($prefix, '/') : '';
        $name = $namingStrategy->name($file);

        $params = [
            'Bucket' => $this->bucket,
            'SourceFile' => $file->getRealPath(),
            // never replace an existing object: the write succeeds only if the key is free
            'IfNoneMatch' => '*',
        ];

        $mimeType = $file->getMimeType();
        if (null !== $mimeType) {
            $params['ContentType'] = $mimeType;
        }

        for ($attempt = 0;; ++$attempt) {
            $key = \ltrim($prefix.'/'.$name, '/');

            try {
                $this->client->putObject($params + ['Key' => $key]);

                return $prefix.'/'.$name;
            } catch (S3Exception $e) {
                // 412: the key exists; 409: a concurrent write of the same key is in flight. Take another key.
                $taken = \in_array($e->getAwsErrorCode(), ['PreconditionFailed', 'ConditionalRequestConflict'], true);
                if ($taken && $attempt < self::MAX_NAME_COLLISIONS) {
                    $name = $this->uniqueName($name);

                    continue;
                }

                throw new RuntimeException(\sprintf('Failed to upload file to S3 bucket "%s" with key "%s": %s', $this->bucket, $key, $e->getMessage()), 0, $e);
            }
        }
    }

    private function uniqueName(string $name): string
    {
        $extension = \pathinfo($name, \PATHINFO_EXTENSION);
        $base = '' !== $extension ? \substr($name, 0, -\strlen($extension) - 1) : $name;
        // drop the suffix of a previous collision so names do not grow
        $base = \preg_replace('/_[0-9a-f]{8}$/', '', $base) ?? $base;

        return $base.'_'.\bin2hex(\random_bytes(4)).('' !== $extension ? '.'.$extension : '');
    }

    public function remove(string $resolvedPath): bool
    {
        try {
            $this->client->deleteObject([
                'Bucket' => $this->bucket,
                'Key' => $resolvedPath,
            ]);
        } catch (S3Exception $e) {
            if ('NoSuchKey' === $e->getAwsErrorCode()) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    public function version(string $resolvedPath): string
    {
        try {
            $head = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $resolvedPath]);
        } catch (S3Exception $e) {
            if (404 === $e->getStatusCode() || \in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
                return '';
            }

            throw $e;
        }

        /** @var array{ETag?: string, VersionId?: string, LastModified?: \DateTimeInterface} $data */
        $data = $head->toArray();

        return \sprintf('%s|%s|%s', \trim($data['ETag'] ?? '', '"'), $data['VersionId'] ?? '', isset($data['LastModified']) ? $data['LastModified']->format('U') : '');
    }

    /**
     * A bucket with versioning deletes exactly the recorded version (a newer replacement is untouched); otherwise the
     * delete is conditional on the ETag (If-Match), which S3 evaluates atomically with the delete. The version id
     * "null" of a bucket with suspended versioning is not unique (every replacement reuses it), so it is treated as
     * no version id: the ETag precondition is kept.
     */
    public function removeIfVersion(string $resolvedPath, string $version): bool
    {
        [$etag, $versionId] = $this->parseVersion($version);
        $params = ['Bucket' => $this->bucket, 'Key' => $resolvedPath] + ('' !== $versionId && 'null' !== $versionId ? ['VersionId' => $versionId] : ['IfMatch' => '"'.$etag.'"']);

        try {
            $this->client->deleteObject($params);
        } catch (S3Exception $e) {
            if ('NoSuchKey' === $e->getAwsErrorCode()) {
                return false;
            }
            if (412 === $e->getStatusCode() || 'PreconditionFailed' === $e->getAwsErrorCode()) {
                throw new OwnershipLostException(\sprintf('The object "%s" is not the one the operation was recorded for.', $resolvedPath), 0, $e);
            }

            throw $e;
        }

        return true;
    }

    public function downloadIfVersion(string $relativePath, string $targetPath, string $version): void
    {
        [$etag, $versionId] = $this->parseVersion($version);

        try {
            $this->fetch($relativePath, $targetPath, ('' !== $etag ? ['IfMatch' => '"'.$etag.'"'] : []) + ('' !== $versionId ? ['VersionId' => $versionId] : []));
        } catch (RuntimeException $e) {
            $previous = $e->getPrevious();
            if ($previous instanceof S3Exception && (412 === $previous->getStatusCode() || \in_array($previous->getAwsErrorCode(), ['PreconditionFailed', 'NoSuchKey', 'NoSuchVersion'], true))) {
                throw new OwnershipLostException($e->getMessage(), 0, $previous);
            }

            throw $e;
        }
    }

    /**
     * @return array{string, string} ETag, version id
     */
    private function parseVersion(string $version): array
    {
        [$etag, $versionId] = \explode('|', $version, 3) + ['', '', ''];
        if ('' === $etag && '' === $versionId) {
            throw new RuntimeException('The recorded version of the object carries neither an ETag nor a version id, a conditional operation is impossible.');
        }

        // a conditional delete of the "null" version without an ETag cannot be made safe
        if ('' === $etag && 'null' === $versionId) {
            throw new RuntimeException('The recorded version of the object is the unversioned "null" version without an ETag, a conditional operation is impossible.');
        }

        return [$etag, $versionId];
    }

    public function resolvePath(string $path): string
    {
        if (\str_contains($path, '..')) {
            throw new RuntimeException(\sprintf('Path traversal detected: "%s" contains "..".', $path));
        }

        return \ltrim($path, '/');
    }

    public function resolveUri(string $path): ?string
    {
        if (null === $this->uriPrefix) {
            return $this->client->getObjectUrl($this->bucket, \ltrim($path, '/'));
        }

        return $this->uriPrefix.'/'.\ltrim($path, '/');
    }

    public function resolveRelativePath(string $path, string $prefix = ''): string
    {
        $prefix = '' !== $prefix ? '/'.\trim($prefix, '/') : '';

        if ('' !== $prefix && \str_starts_with($path, $prefix)) {
            return $path;
        }

        return $prefix.'/'.\ltrim(\basename($path), '/');
    }

    /**
     * Strip the configured URI prefix from a path (e.g. full S3 URL → S3 key).
     * Used by image-bundle's S3Loader which receives the full URI from Twig.
     */
    private function stripUriPrefix(string $path): string
    {
        if (null !== $this->uriPrefix && \str_starts_with($path, $this->uriPrefix)) {
            return \substr($path, \strlen($this->uriPrefix));
        }

        return $path;
    }

    public function download(string $relativePath, string $targetPath): void
    {
        $this->fetch($relativePath, $targetPath, []);
    }

    /**
     * @param array{IfMatch?: string, VersionId?: string} $conditions
     */
    private function fetch(string $relativePath, string $targetPath, array $conditions): void
    {
        $key = \ltrim($this->stripUriPrefix($relativePath), '/');

        try {
            $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => $key,
                'SaveAs' => $targetPath,
            ] + $conditions);
        } catch (S3Exception $e) {
            @\unlink($targetPath);

            throw new RuntimeException(\sprintf('Failed to download file from S3 bucket "%s" with key "%s": %s', $this->bucket, $key, $e->getMessage()), 0, $e);
        }
    }
}
