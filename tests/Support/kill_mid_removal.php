<?php

declare(strict_types=1);

/*
 * Child process of FileSystemRemovalCrashTest: runs removeIfVersion() and kills itself (SIGKILL) as soon as the
 * identity of the claimed file is read, i.e. between the claim and the unlink/restore.
 * usage: php kill_mid_removal.php <dir> <path> <version> <lie>   (lie=1: the name still looks like the expected file)
 */

use ChamberOrchestra\FileBundle\Storage\FileSystemStorage;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $dir, $path, $version, $lie] = $argv;

$storage = new readonly class($dir, null, $version, '1' === $lie) extends FileSystemStorage {
    public function __construct(string $dir, ?string $uri, private string $expected, private bool $lie)
    {
        parent::__construct($dir, $uri);
    }

    public function version(string $resolvedPath): string
    {
        if (\str_contains($resolvedPath, FileSystemStorage::CLAIMS_DIR)) {
            \exec('kill -9 '.\getmypid());
            \sleep(5);
        }

        // simulates a replacement that arrives after the identity of the name was checked
        return $this->lie ? $this->expected : parent::version($resolvedPath);
    }
};

$storage->removeIfVersion($path, $version);
