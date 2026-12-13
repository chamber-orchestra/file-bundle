<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Storage;

use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;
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
        $stat = @\stat($resolvedPath);
        if (false === $stat) {
            return '';
        }
        $hash = @\hash_file('xxh128', $resolvedPath);
        if (false === $hash) {
            throw new RuntimeException(\sprintf('Cannot read the file "%s" to identify it.', $resolvedPath));
        }

        return self::identity($stat['ino'], $stat['size'], $hash);
    }

    /**
     * Ownership protocol of the file system: a name is only ever created exclusively (see upload()) and a stored file
     * is never rewritten in place, so a name changes hands only by unlink + create. The removal first claims the file
     * by an atomic rename to a private name: from then on nobody else can reach that very file, its identity is
     * checked on the claimed file, and it is unlinked only if it is the expected one; otherwise it is put back
     * without overwriting anything. A writer that bypasses the bundle (rewrites in place, renames over a name) is
     * outside this protocol; the content hash in the identity at least detects the former.
     */
    public function removeIfVersion(string $resolvedPath, string $version): bool
    {
        $claim = $resolvedPath.'.'.\bin2hex(\random_bytes(6)).'.removing';
        if (!@\rename($resolvedPath, $claim)) {
            if (!\file_exists($resolvedPath) && !\is_link($resolvedPath)) {
                return false;
            }

            throw new RuntimeException(\sprintf('Cannot claim the file "%s" for removal.', $resolvedPath));
        }

        try {
            $owned = $this->version($claim) === $version;
        } catch (\Throwable $e) {
            $this->restore($claim, $resolvedPath);

            throw $e;
        }

        if ($owned) {
            if (!@\unlink($claim)) {
                $this->restore($claim, $resolvedPath);

                throw new RuntimeException(\sprintf('Cannot remove the file "%s".', $resolvedPath));
            }

            return true;
        }

        // never overwrites: if a newer file already took the name, the claimed one is kept under its claim name
        if (!$this->restore($claim, $resolvedPath)) {
            throw new OwnershipLostException(\sprintf('Another file took over "%s" and the file that replaced it was set aside as "%s".', $resolvedPath, $claim));
        }

        throw new OwnershipLostException(\sprintf('The file "%s" is not the one the operation was recorded for.', $resolvedPath));
    }

    /**
     * Puts a claimed file back under its name without overwriting a file that has taken the name meanwhile.
     * A hard link does that atomically; a file system without hard links gets a rename when the name is free.
     */
    private function restore(string $claim, string $path): bool
    {
        if (@\link($claim, $path)) {
            @\unlink($claim);

            return true;
        }

        // shortcut: check-then-rename has a window on file systems without hard links, upgrade to a link-capable file system
        if (!\file_exists($path) && !\is_link($path) && @\rename($claim, $path)) {
            return true;
        }

        return false;
    }

    public function downloadIfVersion(string $relativePath, string $targetPath, string $version): void
    {
        $sourcePath = $this->resolvePath($relativePath);
        $in = @\fopen($sourcePath, 'rb');
        if (false === $in) {
            throw \file_exists($sourcePath) ? new RuntimeException(\sprintf('Cannot open "%s".', $sourcePath)) : new OwnershipLostException(\sprintf('"%s" does not exist.', $sourcePath));
        }

        // the identity is taken from the handle that is read, not from the name: the copy is of that very file
        $out = @\fopen($targetPath, 'wb');
        if (false === $out) {
            \fclose($in);

            throw new RuntimeException(\sprintf('Cannot write "%s".', $targetPath));
        }

        $stat = \fstat($in);
        $hash = \hash_init('xxh128');
        while (!\feof($in)) {
            $chunk = \fread($in, 1 << 20);
            if (false === $chunk || (\strlen($chunk) > 0 && \strlen($chunk) !== \fwrite($out, $chunk))) {
                \fclose($in);
                \fclose($out);
                @\unlink($targetPath);

                throw new RuntimeException(\sprintf('Failed to copy file from "%s" to "%s".', $sourcePath, $targetPath));
            }
            \hash_update($hash, $chunk);
        }
        \fclose($in);
        \fclose($out);

        if (false === $stat || self::identity($stat['ino'], $stat['size'], \hash_final($hash)) !== $version) {
            @\unlink($targetPath);

            throw new OwnershipLostException(\sprintf('The file "%s" is not the one the operation was recorded for.', $sourcePath));
        }
    }

    private static function identity(int $inode, int $size, string $hash): string
    {
        return \sprintf('%d-%d-%s', $inode, $size, $hash);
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
