<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Storage;

use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;
use ChamberOrchestra\FileBundle\Storage\FileSystemStorage;
use PHPUnit\Framework\TestCase;

class FileSystemRemovalCrashTest extends TestCase
{
    private string $dir;
    private FileSystemStorage $storage;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/fs_removal_crash_'.\bin2hex(\random_bytes(4));
        \mkdir($this->dir);
        $this->storage = new FileSystemStorage($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (\array_merge(\glob($this->dir.'/*') ?: [], \glob($this->dir.'/'.FileSystemStorage::CLAIMS_DIR.'/*') ?: []) as $f) {
            @\unlink($f);
        }
        @\rmdir($this->dir.'/'.FileSystemStorage::CLAIMS_DIR);
        @\rmdir($this->dir);
    }

    private function claim(string $path): string
    {
        return $this->dir.'/'.FileSystemStorage::CLAIMS_DIR.'/'.\hash('xxh128', $path);
    }

    private function killChild(string $path, string $version, bool $lie): void
    {
        // A shell can report either the signal or 128 + the signal. Inspect the child directly.
        $process = \proc_open([\PHP_BINARY, __DIR__.'/../../Support/kill_mid_removal.php', $this->dir, $path, $version, $lie ? '1' : '0'], [], $pipes);
        self::assertIsResource($process);
        do {
            \usleep(1000);
            $status = \proc_get_status($process);
        } while ($status['running']);
        \proc_close($process);

        self::assertTrue($status['signaled']);
        self::assertSame(9, $status['termsig'], 'the child must die by SIGKILL between the claim and the unlink');
    }

    public function testRetryAfterACrashFinishesTheRemovalOfTheExpectedFile(): void
    {
        $path = $this->dir.'/a.txt';
        \file_put_contents($path, 'mine');
        $version = $this->storage->version($path);

        $this->killChild($path, $version, false);

        self::assertTrue($this->storage->removeIfVersion($path, $version), 'a pending claim is not "already gone"');
        self::assertSame([], \glob($this->dir.'/*'), 'the file is gone');
        self::assertSame([], \glob($this->dir.'/'.FileSystemStorage::CLAIMS_DIR.'/*'), 'no orphaned claim is left');
    }

    public function testRetryAfterACrashPutsAReplacementBack(): void
    {
        $path = $this->dir.'/a.txt';
        \file_put_contents($path, 'mine');
        $version = $this->storage->version($path);
        \unlink($path);
        \file_put_contents($path, 'the replacement');

        $this->killChild($path, $version, true);

        try {
            $this->storage->removeIfVersion($path, $version);
            self::fail('the replacement is not the recorded file');
        } catch (OwnershipLostException) {
        }
        self::assertSame('the replacement', \file_get_contents($path));
        self::assertSame([$path], \glob($this->dir.'/*'));
    }

    public function testClaimKeptWhenTheNameWasTakenAndNoAtomicRestoreExists(): void
    {
        $storage = new readonly class($this->dir) extends FileSystemStorage {
            public function version(string $resolvedPath): string
            {
                return \str_contains($resolvedPath, FileSystemStorage::CLAIMS_DIR) ? parent::version($resolvedPath) : 'expected'; // a replacement slipped in after the check
            }

            protected function exclusiveLink(string $from, string $to): bool
            {
                return false;
            }
        };
        $path = $this->dir.'/a.txt';
        \file_put_contents($path, 'replacement');

        try {
            $storage->removeIfVersion($path, 'expected');
            self::fail('expected OwnershipLostException');
        } catch (OwnershipLostException $e) {
            self::assertStringContainsString($this->claim($path), $e->getMessage());
        }
        // no hard links: the claim is kept and nothing is renamed over a name
        self::assertFileExists($this->claim($path));
        self::assertFileDoesNotExist($path);
    }

    public function testNeverRenamesOverAFileThatTookTheNameDuringRestore(): void
    {
        $path = $this->dir.'/a.txt';
        $storage = new readonly class($this->dir, $path) extends FileSystemStorage {
            public function __construct(string $dir, private string $path)
            {
                parent::__construct($dir);
            }

            public function version(string $resolvedPath): string
            {
                return \str_contains($resolvedPath, FileSystemStorage::CLAIMS_DIR) ? parent::version($resolvedPath) : 'expected';
            }

            protected function exclusiveLink(string $from, string $to): bool
            {
                \file_put_contents($this->path, 'newcomer'); // the race window of a check-then-rename

                return false;
            }
        };
        \file_put_contents($path, 'replacement');

        try {
            $storage->removeIfVersion($path, 'expected');
            self::fail('expected OwnershipLostException');
        } catch (OwnershipLostException) {
        }
        self::assertSame('newcomer', \file_get_contents($path));
        self::assertSame('replacement', \file_get_contents($this->claim($path)));
    }

    public function testAForeignFileIsNeverMovedAndAMissingOneWithoutClaimIsGone(): void
    {
        $path = $this->dir.'/a.txt';
        self::assertFalse($this->storage->removeIfVersion($path, 'v'));

        \file_put_contents($path, 'other');
        try {
            $this->storage->removeIfVersion($path, 'v');
            self::fail('expected OwnershipLostException');
        } catch (OwnershipLostException) {
        }
        self::assertSame([$path], \glob($this->dir.'/*'));
    }

    public function testUserFileNamedLikeAClaimCoexistsAndIsNeverTouched(): void
    {
        $a = $this->dir.'/report.pdf';
        $b = $this->dir.'/report.pdf.removing';
        \file_put_contents($a, 'one');
        \file_put_contents($b, 'two');

        self::assertTrue($this->storage->removeIfVersion($a, $this->storage->version($a)));
        self::assertFileDoesNotExist($a);
        self::assertSame('two', \file_get_contents($b));

        \file_put_contents($a, 'one');
        self::assertTrue($this->storage->removeIfVersion($b, $this->storage->version($b)));
        self::assertFileDoesNotExist($b);
        self::assertSame('one', \file_get_contents($a));
    }

    public function testCrashWhileRemovingNextToAFileNamedLikeAClaimStillRecovers(): void
    {
        $a = $this->dir.'/report.pdf';
        $b = $this->dir.'/report.pdf.removing';
        \file_put_contents($a, 'one');
        \file_put_contents($b, 'two');
        $version = $this->storage->version($a);

        $this->killChild($a, $version, false);
        self::assertFileDoesNotExist($a);
        self::assertSame('two', \file_get_contents($b));

        self::assertTrue($this->storage->removeIfVersion($a, $version));
        self::assertSame([$b], \glob($this->dir.'/*'));
        self::assertSame([], \glob($this->dir.'/'.FileSystemStorage::CLAIMS_DIR.'/*'));
    }

    public function testTheClaimsDirectoryIsReserved(): void
    {
        $this->expectException(\ChamberOrchestra\FileBundle\Exception\RuntimeException::class);
        $this->storage->resolvePath('/'.FileSystemStorage::CLAIMS_DIR.'/x');
    }
}
