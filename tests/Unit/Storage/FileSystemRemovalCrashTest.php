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
        foreach (\glob($this->dir.'/*') ?: [] as $f) {
            @\unlink($f);
        }
        @\rmdir($this->dir);
    }

    private function killChild(string $path, string $version, bool $lie): void
    {
        \exec(\sprintf('php %s %s %s %s %d', \escapeshellarg(__DIR__.'/../../Support/kill_mid_removal.php'), \escapeshellarg($this->dir), \escapeshellarg($path), \escapeshellarg($version), $lie), $out, $code);
        self::assertSame(137, $code, 'the child must die by SIGKILL between the claim and the unlink');
    }

    public function testRetryAfterACrashFinishesTheRemovalOfTheExpectedFile(): void
    {
        $path = $this->dir.'/a.txt';
        \file_put_contents($path, 'mine');
        $version = $this->storage->version($path);

        $this->killChild($path, $version, false);

        self::assertTrue($this->storage->removeIfVersion($path, $version), 'a pending claim is not "already gone"');
        self::assertSame([], \glob($this->dir.'/*'), 'neither the file nor an orphaned claim is left');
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
                return \str_contains($resolvedPath, '.removing') ? parent::version($resolvedPath) : 'expected'; // a replacement slipped in after the check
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
            self::assertStringContainsString($path.'.removing', $e->getMessage());
        }
        // no hard links: the claim is kept and nothing is renamed over a name
        self::assertFileExists($path.'.removing');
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
                return \str_contains($resolvedPath, '.removing') ? parent::version($resolvedPath) : 'expected';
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
        self::assertSame('replacement', \file_get_contents($path.'.removing'));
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
}
