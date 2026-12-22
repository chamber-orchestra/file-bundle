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
    /** Reserved top-level directory of the storage root: removal claims live here, apart from user files. */
    public const CLAIMS_DIR = '.file-bundle-claims';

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
        $this->assertNotReserved($prefix);
        $uploadPath = $this->resolvePath($prefix);

        if (!\is_dir($uploadPath)) {
            \mkdir($uploadPath, 0755, true);
        }

        $name = $namingStrategy->name($file, $uploadPath);
        if ('' === $prefix && self::CLAIMS_DIR === $name) {
            throw new RuntimeException(\sprintf('The file name "%s" is reserved.', $name));
        }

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
     * is never rewritten in place, so a name changes hands only by unlink + create.
     *
     * Crash-safe removal, one deterministic claim per path: "<root>/.file-bundle-claims/<xxh128 of the path>". The claim
     * lives in a reserved directory of the storage root (created lazily, same file system, so the rename is atomic),
     * never next to user files: a user file such as "report.pdf.removing" cannot collide with it, and resolvePath()
     * and upload() refuse that directory name, so it is never served or produced as user content. Claims of 8.2.3
     * ("<path>.removing") are not recognised any more.
     *  1. a claim that already exists is a removal that died half way: it is settled first (step 4);
     *  2. the identity of the name is checked BEFORE anything is moved: a missing name is "gone" (false), a different
     *     file is "ownership lost", so a file that is not ours is never even touched;
     *  3. the file is claimed by an atomic rename to the claim name (a replacement may still slip in between 2 and 3);
     *  4. the identity is checked on the claimed file: the expected one is unlinked (true), any other is put back by
     *     an atomic exclusive hard link (never over a file that took the name) and "ownership lost" is raised. Where
     *     the put-back is impossible (the name was taken, or no hard links) the claim is KEPT and its path is
     *     reported in the exception.
     * A death at any point leaves the file under its name or under the claim, never nowhere: the retry sees the claim
     * and does step 4, so "missing" never hides a pending claim. Concurrent removals of one path are serialised by
     * the outbox. A writer that bypasses the bundle (rewrites in place, renames over a name) is outside this protocol;
     * the content hash in the identity at least detects the former.
     */
    public function removeIfVersion(string $resolvedPath, string $version): bool
    {
        $claim = $this->claimPath($resolvedPath);

        if (!\file_exists($claim) && !\is_link($claim)) {
            $current = $this->version($resolvedPath);
            if ('' === $current) {
                return false;
            }
            if ($current !== $version) {
                throw new OwnershipLostException(\sprintf('The file "%s" is not the one the operation was recorded for.', $resolvedPath));
            }

            if (!\is_dir(\dirname($claim)) && !@\mkdir(\dirname($claim), 0755, true) && !\is_dir(\dirname($claim))) {
                throw new RuntimeException(\sprintf('Cannot create the claims directory for "%s".', $resolvedPath));
            }

            if (!@\rename($resolvedPath, $claim)) {
                if (!\file_exists($resolvedPath) && !\is_link($resolvedPath)) {
                    return false;
                }

                throw new RuntimeException(\sprintf('Cannot claim the file "%s" for removal.', $resolvedPath));
            }
        }

        try {
            $owned = '' !== $version && $this->version($claim) === $version;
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

        if (!$this->restore($claim, $resolvedPath)) {
            throw new OwnershipLostException(\sprintf('Another file took over "%s" (or hard links are unavailable) and the file that replaced it was set aside as "%s".', $resolvedPath, $claim));
        }

        throw new OwnershipLostException(\sprintf('The file "%s" is not the one the operation was recorded for.', $resolvedPath));
    }

    private function claimPath(string $resolvedPath): string
    {
        return $this->uploadPath.'/'.self::CLAIMS_DIR.'/'.\hash('xxh128', $resolvedPath);
    }

    private function assertNotReserved(string $path): void
    {
        if (self::CLAIMS_DIR === \explode('/', \ltrim($path, '/'))[0]) {
            throw new RuntimeException(\sprintf('The path "%s" is reserved.', $path));
        }
    }

    /**
     * Puts a claimed file back under its name, only ever by an exclusive link: a file that has taken the name meanwhile
     * is never overwritten, and without hard links the claim simply stays.
     */
    private function restore(string $claim, string $path): bool
    {
        if ($this->exclusiveLink($claim, $path)) {
            @\unlink($claim);

            return true;
        }

        // a death between the link and the unlink of an earlier attempt: the name already is this very file
        $a = @\stat($claim);
        $b = @\stat($path);
        if (false !== $a && false !== $b && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev']) {
            @\unlink($claim);

            return true;
        }

        return false;
    }

    /** Atomic and exclusive (fails when $to exists); a seam for tests. */
    protected function exclusiveLink(string $from, string $to): bool
    {
        return @\link($from, $to);
    }

    public function downloadIfVersion(string $relativePath, string $targetPath, string $version): void
    {
        $sourcePath = $this->resolvePath($relativePath);
        $in = @\fopen($sourcePath, 'rb');
        if (false === $in) {
            throw \file_exists($sourcePath) ? new RuntimeException(\sprintf('Cannot open "%s".', $sourcePath)) : new OwnershipLostException(\sprintf('"%s" does not exist.', $sourcePath));
        }

        // A different inode or size already disproves ownership. Check the opened handle before creating a copy.
        $stat = \fstat($in);
        if (false === $stat || !\str_starts_with($version, self::identity($stat['ino'], $stat['size'], ''))) {
            \fclose($in);

            throw new OwnershipLostException(\sprintf('The file "%s" is not the one the operation was recorded for.', $sourcePath));
        }

        $out = @\fopen($targetPath, 'wb');
        if (false === $out) {
            \fclose($in);

            throw new RuntimeException(\sprintf('Cannot write "%s".', $targetPath));
        }

        $hash = \hash_init('xxh128');
        $chunkSize = \min(256 * 1024, \max(8192, $stat['size']));
        while (!\feof($in)) {
            $chunk = \fread($in, $chunkSize);
            if (false === $chunk || (\strlen($chunk) > 0 && \strlen($chunk) !== \fwrite($out, $chunk))) {
                \fclose($in);
                \fclose($out);
                @\unlink($targetPath);

                throw new RuntimeException(\sprintf('Failed to copy file from "%s" to "%s".', $sourcePath, $targetPath));
            }
            \hash_update($hash, $chunk);
            unset($chunk); // Release the buffer before allocating the next one.
        }
        \fclose($in);
        \fclose($out);

        if (self::identity($stat['ino'], $stat['size'], \hash_final($hash)) !== $version) {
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

        $this->assertNotReserved($path);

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
