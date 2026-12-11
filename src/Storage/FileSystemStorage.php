<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Storage;

use ChamberOrchestra\FileBundle\Exception\RuntimeException;
use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface;
use Symfony\Component\HttpFoundation\File\File;

readonly class FileSystemStorage implements StorageInterface, VersionAwareStorageInterface
{
    private string $uploadPath;
    private ?string $uriPrefix;

    public function __construct(string $uploadPath, ?string $uriPrefix = null)
    {
        $this->uploadPath = \rtrim($uploadPath, '/');
        $this->uriPrefix = null !== $uriPrefix ? '/'.\trim($uriPrefix, '/') : null;
    }

    public function upload(File $file, NamingStrategyInterface $namingStrategy, string $prefix = ''): string
    {
        $prefix = '' !== $prefix ? '/'.\trim($prefix, '/') : '';
        $uploadPath = $this->resolvePath($prefix);

        if (!\is_dir($uploadPath)) {
            \mkdir($uploadPath, 0755, true);
        }

        $name = $namingStrategy->name($file, $uploadPath);

        if (\str_contains($name, '/') || \str_contains($name, '\\') || \str_contains($name, '..')) {
            throw new RuntimeException(\sprintf('Invalid filename "%s" returned by naming strategy "%s". Filenames must not contain directory separators or "..".', $name, $namingStrategy::class));
        }

        // Reserve the name atomically (exclusive create): file_exists() in a naming strategy cannot
        // close the race between two concurrent uploads of the same name.
        $attempt = 0;
        while (false === ($reservation = @\fopen($uploadPath.'/'.$name, 'x'))) {
            if (++$attempt > 5 || !\file_exists($uploadPath.'/'.$name)) {
                throw new RuntimeException(\sprintf('Cannot reserve the file name "%s" in "%s".', $name, $uploadPath));
            }
            $extension = \pathinfo($name, \PATHINFO_EXTENSION);
            $base = '' !== $extension ? \substr($name, 0, -\strlen($extension) - 1) : $name;
            $name = \preg_replace('/_[0-9a-f]{8}$/', '', $base).'_'.\bin2hex(\random_bytes(4)).('' !== $extension ? '.'.$extension : '');
        }
        \fclose($reservation);

        try {
            $file->move($uploadPath, $name);
        } catch (\Throwable $e) {
            @\unlink($uploadPath.'/'.$name);

            throw $e;
        }

        return $prefix.'/'.$name;
    }

    public function remove(string $resolvedPath): bool
    {
        if (!\file_exists($resolvedPath) && !\is_link($resolvedPath)) {
            return false;
        }

        // a failed unlink must not look like "already gone": the outbox would drop the row and orphan the file
        if (!@\unlink($resolvedPath)) {
            throw new RuntimeException(\sprintf('Cannot remove the file "%s".', $resolvedPath));
        }

        return true;
    }

    public function version(string $resolvedPath): string
    {
        \clearstatcache(true, $resolvedPath);
        // shortcut: inode+size+mtime(second), a new file with all three equal is not told apart; upgrade to a content hash if that matters
        $stat = @\lstat($resolvedPath);

        return false === $stat ? '' : \sprintf('%d-%d-%d', $stat['ino'], $stat['size'], $stat['mtime']);
    }

    public function resolvePath(string $path): string
    {
        if (\str_contains($path, '..')) {
            throw new RuntimeException(\sprintf('Path traversal detected: "%s" contains "..".', $path));
        }

        return $this->uploadPath.$path;
    }

    public function resolveUri(string $path): ?string
    {
        if (null === $this->uriPrefix) {
            return null;
        }

        return $this->uriPrefix.$path;
    }

    public function resolveRelativePath(string $path, string $prefix = ''): string
    {
        if (\str_starts_with($path, $this->uploadPath)) {
            return \substr($path, \strlen($this->uploadPath));
        }

        return $path;
    }

    public function download(string $relativePath, string $targetPath): void
    {
        $sourcePath = $this->resolvePath($relativePath);

        if (!\is_file($sourcePath)) {
            throw new RuntimeException(\sprintf('Cannot download file: "%s" does not exist.', $sourcePath));
        }

        if (!\copy($sourcePath, $targetPath)) {
            throw new RuntimeException(\sprintf('Failed to copy file from "%s" to "%s".', $sourcePath, $targetPath));
        }
    }
}
