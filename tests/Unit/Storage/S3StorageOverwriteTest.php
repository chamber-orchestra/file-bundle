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
use ChamberOrchestra\FileBundle\NamingStrategy\OriginNamingStrategy;
use ChamberOrchestra\FileBundle\Storage\S3Storage;
use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class S3StorageOverwriteTest extends TestCase
{
    /** @var array<string, string> */
    private array $bucket = [];

    private function storage(): S3Storage
    {
        $client = new S3Client([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'k', 'secret' => 's'],
            // an S3 that honours conditional writes (If-None-Match: *)
            'handler' => function (CommandInterface $command) {
                $key = $command['Key'];
                if ('*' === ($command['IfNoneMatch'] ?? null) && isset($this->bucket[$key])) {
                    return Create::rejectionFor(new S3Exception('conflict', $command, ['code' => 'PreconditionFailed', 'response' => new \GuzzleHttp\Psr7\Response(412)]));
                }
                $this->bucket[$key] = (string) $command['Body'];

                return Create::promiseFor(new Result([]));
            },
        ]);

        return new S3Storage($client, 'b');
    }

    private function upload(S3Storage $storage, string $content): string
    {
        $tmp = \tempnam(\sys_get_temp_dir(), 'up');
        \file_put_contents($tmp, $content);

        return $storage->upload(new UploadedFile($tmp, 'document.pdf', 'application/pdf', null, true), new OriginNamingStrategy(), 'docs');
    }

    public function testSameNamedUploadsDoNotOverwriteEachOther(): void
    {
        $storage = $this->storage();

        $first = $this->upload($storage, 'first');
        $second = $this->upload($storage, 'second');

        self::assertSame('/docs/document.pdf', $first);
        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('#^/docs/document_[0-9a-f]{8}\.pdf$#', $second);
        self::assertSame('first', $this->bucket['docs/document.pdf']);
        self::assertSame('second', $this->bucket[\ltrim($second, '/')]);
    }
}
