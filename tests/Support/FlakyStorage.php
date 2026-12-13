<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Support;

use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\VersionAwareStorageInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Decorates a real storage and fails download/remove on demand (a counter of calls is kept).
 */
final class FlakyStorage implements StorageInterface, VersionAwareStorageInterface
{
    public int $failRemove = 0;
    public int $failDownload = 0;
    public int $failVersion = 0;
    public int $downloads = 0;
    public int $removes = 0;
    /** @var (callable(): void)|null runs inside download(), after the counter was bumped */
    public $onDownload;
    /** controlled storage latency of a removal, microseconds (benchmark) */
    public int $removeDelayUs = 0;
    /** @var (callable(string): void)|null called with the path when a removal starts (benchmark) */
    public $onRemove;

    public function __construct(private readonly StorageInterface $inner)
    {
    }

    public function upload(File $file, NamingStrategyInterface $namingStrategy, string $prefix = ''): string
    {
        return $this->inner->upload($file, $namingStrategy, $prefix);
    }

    public function remove(string $resolvedPath): bool
    {
        ++$this->removes;
        $this->delayRemove($resolvedPath);
        if ($this->failRemove > 0) {
            --$this->failRemove;
            throw new \RuntimeException('storage down');
        }

        return $this->inner->remove($resolvedPath);
    }

    private function delayRemove(string $resolvedPath): void
    {
        if (null !== $this->onRemove) {
            ($this->onRemove)($resolvedPath);
        }
        if ($this->removeDelayUs > 0) {
            \usleep($this->removeDelayUs);
        }
    }

    public function resolvePath(string $path): string
    {
        return $this->inner->resolvePath($path);
    }

    public function resolveRelativePath(string $path, string $prefix = ''): string
    {
        return $this->inner->resolveRelativePath($path, $prefix);
    }

    public function resolveUri(string $path): ?string
    {
        return $this->inner->resolveUri($path);
    }

    public function download(string $relativePath, string $targetPath): void
    {
        ++$this->downloads;
        if (null !== $this->onDownload) {
            ($this->onDownload)();
        }
        if ($this->failDownload > 0) {
            --$this->failDownload;
            // like an SDK that died half way: a partial body is left behind
            \file_put_contents($targetPath, 'partial');

            throw new \RuntimeException('download failed');
        }

        $this->inner->download($relativePath, $targetPath);
    }

    public function version(string $resolvedPath): string
    {
        \assert($this->inner instanceof VersionAwareStorageInterface);
        if ($this->failVersion > 0) {
            --$this->failVersion;

            throw new \RuntimeException('HEAD timeout');
        }

        return $this->inner->version($resolvedPath);
    }

    public function removeIfVersion(string $resolvedPath, string $version): bool
    {
        \assert($this->inner instanceof VersionAwareStorageInterface);
        ++$this->removes;
        $this->delayRemove($resolvedPath);
        if ($this->failRemove > 0) {
            --$this->failRemove;
            throw new \RuntimeException('storage down');
        }

        return $this->inner->removeIfVersion($resolvedPath, $version);
    }

    public function downloadIfVersion(string $relativePath, string $targetPath, string $version): void
    {
        \assert($this->inner instanceof VersionAwareStorageInterface);
        ++$this->downloads;
        if (null !== $this->onDownload) {
            ($this->onDownload)();
        }
        if ($this->failDownload > 0) {
            --$this->failDownload;
            \file_put_contents($targetPath, 'partial');

            throw new \RuntimeException('download failed');
        }

        $this->inner->downloadIfVersion($relativePath, $targetPath, $version);
    }
}
