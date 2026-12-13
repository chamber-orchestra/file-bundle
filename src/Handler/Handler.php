<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Handler;

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\FileBundle\Events\PostRemoveEvent;
use ChamberOrchestra\FileBundle\Events\PostUploadEvent;
use ChamberOrchestra\FileBundle\Events\PreRemoveEvent;
use ChamberOrchestra\FileBundle\Events\PreUploadEvent;
use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;
use ChamberOrchestra\FileBundle\Exception\RuntimeException;
use ChamberOrchestra\FileBundle\Mapping\Configuration\UploadableConfiguration;
use ChamberOrchestra\FileBundle\Model\File;
use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyFactory;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use ChamberOrchestra\FileBundle\Storage\VersionAwareStorageInterface;
use ChamberOrchestra\FileBundle\Util\ActiveContent;
use ChamberOrchestra\MetadataBundle\Mapping\ExtensionMetadataInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Handler
{
    public function __construct(
        private readonly StorageResolver $storageResolver,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly string $archivePath,
        /** @var list<string> names of the storages that may publish active content (HTML, SVG, scripts) */
        private readonly array $activeContentStorages = [],
    ) {
    }

    public function notify(ExtensionMetadataInterface $metadata, object $entity, string $fieldName): void
    {
        $file = $metadata->getFieldValue($entity, $fieldName);
        if (null !== $file && !$file instanceof \Symfony\Component\HttpFoundation\File\File) {
            return;
        }

        // File was injected by us — the mappedBy field is already correct
        if ($file instanceof File) {
            return;
        }

        $config = $this->getConfig($metadata);
        $storage = $this->resolveStorage($config);
        $mapping = $config->getMapping($fieldName);

        // if the path will be the same, uow changeSet will be empty
        /** @var string $mappedBy */
        $mappedBy = $mapping['mappedBy'];
        $path = (null !== $file && $file->isFile()) ? $storage->resolveRelativePath($file->getRealPath(), $config->getPrefix()) : null;
        $metadata->setFieldValue($entity, $mappedBy, $path);
    }

    public function update(ExtensionMetadataInterface $metadata, object $object, string $fieldName): void
    {
        $config = $this->getConfig($metadata);
        $storage = $this->resolveStorage($config);
        $mapping = $config->getMapping($fieldName);
        /** @var string $inversedBy */
        $inversedBy = $mapping['inversedBy'];
        $file = $metadata->getFieldValue($object, $inversedBy);

        if (!$file instanceof \Symfony\Component\HttpFoundation\File\File) {
            $metadata->setFieldValue($object, $fieldName, null);

            return;
        }

        $relativePath = $storage->resolveRelativePath($file->getPathname(), $config->getPrefix());
        $metadata->setFieldValue($object, $fieldName, $relativePath);
    }

    public function upload(ExtensionMetadataInterface $metadata, object $object, string $fieldName): void
    {
        $config = $this->getConfig($metadata);
        $storage = $this->resolveStorage($config);
        $mapping = $config->getMapping($fieldName);
        /** @var string $inversedBy */
        $inversedBy = $mapping['inversedBy'];
        $file = $metadata->getFieldValue($object, $inversedBy);

        if (!$file instanceof \Symfony\Component\HttpFoundation\File\File) {
            throw new RuntimeException(\sprintf("The uploaded file is not an instance of '%s'.", \Symfony\Component\HttpFoundation\File\File::class));
        }

        if (!\in_array($config->getStorage(), $this->activeContentStorages, true) && ActiveContent::isActive($file)) {
            throw new RuntimeException(\sprintf('Refusing to publish active content ("%s") to the storage "%s"; set allow_active_content: true on this storage to permit it.', $file->getFilename(), $config->getStorage()));
        }

        $this->dispatcher->dispatch(new PreUploadEvent($object, $file, $fieldName));

        $namingStrategy = NamingStrategyFactory::create($config->getNamingStrategy());
        $relativePath = $storage->upload($file, $namingStrategy, $config->getPrefix());

        $resolvedPath = $storage->resolvePath($relativePath);
        $uri = $storage->resolveUri($relativePath);

        $file = new File($resolvedPath, $uri);
        $metadata->setFieldValue($object, $inversedBy, $file);

        $this->dispatcher->dispatch(new PostUploadEvent($object, $file, $fieldName));
    }

    /**
     * @param (callable(): void)|null $afterRemove called once the storage no longer holds the file, before PostRemoveEvent
     * @param string|null             $version     identity of the object to remove (see version()); the removal is then conditional
     *                                             on it, also against a replacement made by a PreRemoveEvent listener
     *
     * @throws OwnershipLostException another object holds the name (it is left alone, no PostRemoveEvent)
     */
    public function remove(object $entity, string $storageName, ?string $relativePath, ?callable $afterRemove = null, ?string $version = null): void
    {
        if (null === $relativePath) {
            return;
        }

        $storage = $this->storageResolver->get($storageName);

        $resolvedPath = $storage->resolvePath($relativePath);
        $resolvedUri = $storage->resolveUri($relativePath);

        $this->dispatcher->dispatch(new PreRemoveEvent($entity, $relativePath, $resolvedPath, $resolvedUri));
        $this->removeStored($storage, $resolvedPath, $version);
        if (null !== $afterRemove) {
            $afterRemove();
        }
        $this->dispatcher->dispatch(new PostRemoveEvent($entity, $relativePath, $resolvedPath, $resolvedUri));
    }

    /**
     * Copies the file to the archive and removes it from the storage. A convenience for callers outside the
     * outbox; the outbox runs the stages separately (copyToArchive, then a guarded removal) and keeps their state.
     */
    public function archive(string $storageName, ?string $relativePath, ?string $operationId = null): void
    {
        if (null === $relativePath) {
            return;
        }

        $this->copyToArchive($storageName, $relativePath, $operationId ?? \bin2hex(\random_bytes(16)));
        $this->discard($storageName, $relativePath);
    }

    /**
     * Copies the file to the archive directory of one outbox operation (`<archive_path>/<operation id>/<path>`) and
     * returns the target. The target belongs to the operation alone: another file or an older archive under the
     * same name is never mistaken for this copy, and repeating the call overwrites only its own earlier result.
     * A failure always throws (the source stays) and leaves no partial file. With $version the copy is of the object
     * of that identity only (OwnershipLostException otherwise).
     */
    public function copyToArchive(string $storageName, string $relativePath, string $operationId, ?string $version = null): string
    {
        if (\str_contains($relativePath, '..')) {
            throw new RuntimeException(\sprintf('Path traversal detected: "%s" contains "..".', $relativePath));
        }

        if (1 !== \preg_match('/^[0-9a-f]{16,64}$/', $operationId)) {
            throw new RuntimeException('The archive operation id must be a hexadecimal string.');
        }

        $storage = $this->storageResolver->get($storageName);

        $archiveTarget = \rtrim($this->archivePath, '/').'/'.$operationId.'/'.\ltrim($relativePath, '/');
        $archiveDir = \dirname($archiveTarget);

        if (!\is_dir($archiveDir) && !@\mkdir($archiveDir, 0755, true) && !\is_dir($archiveDir)) {
            throw new RuntimeException(\sprintf('Cannot create the archive directory "%s".', $archiveDir));
        }

        $partial = $archiveTarget.'.'.\bin2hex(\random_bytes(4)).'.part';

        try {
            if (null !== $version && $storage instanceof VersionAwareStorageInterface) {
                $storage->downloadIfVersion($relativePath, $partial, $version);
            } else {
                $storage->download($relativePath, $partial);
            }

            if (!\is_file($partial) || !\rename($partial, $archiveTarget)) {
                throw new RuntimeException(\sprintf('Failed to move the archived file to "%s".', $archiveTarget));
            }
        } catch (\Throwable $e) {
            // the SDK may leave a partial body or an error answer behind
            @\unlink($partial);

            throw $e;
        }

        return $archiveTarget;
    }

    /**
     * The identity of the stored object (see VersionAwareStorageInterface): null when the storage reports none,
     * '' when nothing is stored under the path.
     */
    public function version(string $storageName, string $relativePath): ?string
    {
        $storage = $this->storageResolver->get($storageName);

        return $storage instanceof VersionAwareStorageInterface ? $storage->version($storage->resolvePath($relativePath)) : null;
    }

    public function isVersioned(string $storageName): bool
    {
        return $this->storageResolver->get($storageName) instanceof VersionAwareStorageInterface;
    }

    public function resolveUri(string $storageName, string $relativePath): ?string
    {
        return $this->storageResolver->get($storageName)->resolveUri($relativePath);
    }

    /**
     * Announces that the file left its storage, so derived data (image variants, caches) gets dropped. Needs no
     * entity: it is driven by the outbox row and may be repeated.
     */
    public function invalidate(string $operationId, string $storageName, string $relativePath, ?string $uri, ?string $version): void
    {
        $storage = $this->storageResolver->get($storageName);

        $this->dispatcher->dispatch(new FileInvalidationEvent(
            $operationId,
            $storageName,
            $relativePath,
            $storage->resolvePath($relativePath),
            $uri ?? $storage->resolveUri($relativePath),
            $version,
        ));
    }

    /**
     * Removes a file without dispatching events (the owning entity is unavailable, e.g. on an outbox retry).
     */
    public function discard(string $storageName, string $relativePath, ?string $version = null): void
    {
        $storage = $this->storageResolver->get($storageName);
        $this->removeStored($storage, $storage->resolvePath($relativePath), $version);
    }

    private function removeStored(StorageInterface $storage, string $resolvedPath, ?string $version): void
    {
        if (null !== $version && $storage instanceof VersionAwareStorageInterface) {
            $storage->removeIfVersion($resolvedPath, $version);
        } else {
            $storage->remove($resolvedPath);
        }
    }

    public function inject(ExtensionMetadataInterface $metadata, object $object, string $fieldName): void
    {
        $config = $this->getConfig($metadata);
        $storage = $this->resolveStorage($config);
        $mapping = $config->getMapping($fieldName);

        /** @var string $mappedBy */
        $mappedBy = $mapping['mappedBy'];
        /** @var string|null $relativePath */
        $relativePath = $metadata->getFieldValue($object, $mappedBy);

        if (null === $relativePath) {
            $metadata->setFieldValue($object, $fieldName, null);

            return;
        }

        $path = $storage->resolvePath($relativePath);
        $uri = $storage->resolveUri($relativePath);

        $file = new File($path, $uri);
        $metadata->setFieldValue($object, $fieldName, $file);
    }

    private function getConfig(ExtensionMetadataInterface $metadata): UploadableConfiguration
    {
        $config = $metadata->getConfiguration(UploadableConfiguration::class);

        if (!$config instanceof UploadableConfiguration) {
            throw new RuntimeException(\sprintf("Expected '%s' configuration, got '%s'.", UploadableConfiguration::class, \get_debug_type($config)));
        }

        return $config;
    }

    private function resolveStorage(UploadableConfiguration $config): StorageInterface
    {
        return $this->storageResolver->get($config->getStorage());
    }
}
