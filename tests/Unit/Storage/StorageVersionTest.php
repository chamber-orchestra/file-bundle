<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Storage;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use ChamberOrchestra\FileBundle\Storage\FileSystemStorage;
use ChamberOrchestra\FileBundle\Storage\S3Storage;
use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\TestCase;

class StorageVersionTest extends TestCase
{
    public function testFileSystemVersionTellsAnotherFileUnderTheSameNameApart(): void
    {
        $dir = \sys_get_temp_dir().'/file_bundle_version_'.\bin2hex(\random_bytes(4));
        \mkdir($dir);
        $storage = new FileSystemStorage($dir);

        self::assertSame('', $storage->version($dir.'/a'));

        \file_put_contents($dir.'/a', 'one');
        $first = $storage->version($dir.'/a');
        self::assertNotSame('', $first);
        self::assertSame($first, $storage->version($dir.'/a'));

        \unlink($dir.'/a');
        \file_put_contents($dir.'/a', 'a longer content');
        self::assertNotSame($first, $storage->version($dir.'/a'));

        \unlink($dir.'/a');
        \rmdir($dir);
    }

    public function testS3VersionUsesTheHeadAnswerAndMapsAMissingKeyToEmpty(): void
    {
        $objects = ['k' => ['ETag' => '"abc"', 'LastModified' => new \DateTimeImmutable('@1700000000')]];
        $client = new S3Client([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'k', 'secret' => 's'],
            'handler' => static function (CommandInterface $command) use (&$objects) {
                if (!isset($objects[$command['Key']])) {
                    return Create::rejectionFor(new S3Exception('missing', $command, ['code' => 'NotFound', 'response' => new \GuzzleHttp\Psr7\Response(404)]));
                }

                return Create::promiseFor(new Result($objects[$command['Key']]));
            },
        ]);
        $storage = new S3Storage($client, 'b');

        self::assertSame('abc||1700000000', $storage->version('k'));
        self::assertSame('', $storage->version('gone'));

        $objects['k'] = ['ETag' => '"abc"', 'LastModified' => new \DateTimeImmutable('@1700000009')];
        self::assertSame('abc||1700000009', $storage->version('k'), 'same content, new object');
    }

    /**
     * @param list<array<string, mixed>> $calls
     */
    private function recordingClient(array &$calls, int $deleteStatus = 204): S3Client
    {
        return new S3Client([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'k', 'secret' => 's'],
            'handler' => static function (CommandInterface $command) use (&$calls) {
                $calls[] = ['name' => $command->getName()] + $command->toArray();

                return Create::promiseFor(new Result([]));
            },
        ]);
    }

    public function testRemoveIfVersionKeepsTheEtagPreconditionForTheSuspendedVersioningNullVersion(): void
    {
        $calls = [];
        $storage = new S3Storage($this->recordingClient($calls), 'b');

        $storage->removeIfVersion('k', 'abc|null|1700000000');

        self::assertSame('"abc"', $calls[0]['IfMatch'] ?? null, 'the "null" version id is reused by replacements, it is not unique');
    }

    public function testRemoveIfVersionDeletesAUniqueVersionByItsId(): void
    {
        $calls = [];
        $storage = new S3Storage($this->recordingClient($calls), 'b');

        $storage->removeIfVersion('k', 'abc|v123|1700000000');

        self::assertSame('v123', $calls[0]['VersionId'] ?? null);
    }

    public function testDownloadIfVersionSendsNoEmptyIfMatchWhenThereIsNoEtag(): void
    {
        $calls = [];
        $storage = new S3Storage($this->recordingClient($calls), 'b');

        $storage->downloadIfVersion('/k', \sys_get_temp_dir().'/dl_'.\bin2hex(\random_bytes(4)), '|v123|1700000000');

        self::assertArrayNotHasKey('IfMatch', $calls[0]);
        self::assertSame('v123', $calls[0]['VersionId'] ?? null);
    }
}
