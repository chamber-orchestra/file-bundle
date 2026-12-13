<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Handler;

use ChamberOrchestra\FileBundle\Events\PostRemoveEvent;
use ChamberOrchestra\FileBundle\Events\PostUploadEvent;
use ChamberOrchestra\FileBundle\Events\PreRemoveEvent;
use ChamberOrchestra\FileBundle\Events\PreUploadEvent;
use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;
use ChamberOrchestra\FileBundle\Exception\RuntimeException;
use ChamberOrchestra\FileBundle\Handler\Handler;
use ChamberOrchestra\FileBundle\Mapping\Attribute\Uploadable;
use ChamberOrchestra\FileBundle\Mapping\Configuration\UploadableConfiguration;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use ChamberOrchestra\FileBundle\Storage\VersionAwareStorageInterface;
use ChamberOrchestra\MetadataBundle\Mapping\ExtensionMetadataInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class HandlerTest extends TestCase
{
    private StorageInterface&MockObject $storage;
    private EventDispatcherInterface&MockObject $dispatcher;
    private ExtensionMetadataInterface&MockObject $metadata;
    private Handler $handler;
    private UploadableConfiguration $config;

    protected function setUp(): void
    {
        $this->storage = $this->createMock(StorageInterface::class);
        $this->dispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->metadata = $this->createMock(ExtensionMetadataInterface::class);

        $resolver = new StorageResolver();
        $resolver->add('default', $this->storage);

        $this->handler = new Handler($resolver, $this->dispatcher, \sys_get_temp_dir().'/file_bundle_archive_test');

        $this->config = new UploadableConfiguration(new Uploadable(prefix: 'test'));
        $this->config->mapField('file', ['upload' => true, 'mappedBy' => 'filePath']);
        $this->config->mapField('filePath', ['inversedBy' => 'file']);

        $this->metadata->method('getConfiguration')
            ->with(UploadableConfiguration::class)
            ->willReturn($this->config);
    }

    public function testNotifySetsRelativePath(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new File($tmpFile);
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn($file);

        $this->storage->method('resolveRelativePath')
            ->willReturn('/test/file.txt');

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', '/test/file.txt');

        $this->handler->notify($this->metadata, $entity, 'file');

        \unlink($tmpFile);
    }

    public function testNotifySetsNullWhenNoFile(): void
    {
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn(null);

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', null);

        $this->handler->notify($this->metadata, $entity, 'file');
    }

    public function testNotifyIgnoresNonFileValues(): void
    {
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn('string-value');

        $this->metadata->expects(self::never())
            ->method('setFieldValue');

        $this->handler->notify($this->metadata, $entity, 'file');
    }

    public function testUpdateSetsPathFromInversedBy(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new File($tmpFile);
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn($file);

        $this->storage->method('resolveRelativePath')
            ->willReturn('/test/file.txt');

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', '/test/file.txt');

        $this->handler->update($this->metadata, $entity, 'filePath');

        \unlink($tmpFile);
    }

    public function testUpdateSetsNullWhenFileIsNull(): void
    {
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn(null);

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', null);

        $this->handler->update($this->metadata, $entity, 'filePath');
    }

    public function testUploadDelegatesToStorageAndCreatesModelFile(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new UploadedFile($tmpFile, 'original.txt', 'text/plain', null, true);
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn($file);

        $this->storage->method('upload')
            ->willReturn('/test/hashed.txt');

        $this->storage->method('resolvePath')
            ->with('/test/hashed.txt')
            ->willReturn('/uploads/test/hashed.txt');

        $this->storage->method('resolveUri')
            ->with('/test/hashed.txt')
            ->willReturn('/uploads/test/hashed.txt');

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'file', self::isInstanceOf(\ChamberOrchestra\FileBundle\Model\File::class));

        $this->handler->upload($this->metadata, $entity, 'filePath');

        @\unlink($tmpFile);
    }

    public function testUploadDispatchesPreAndPostUploadEvents(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new UploadedFile($tmpFile, 'nocturne.pdf', 'application/pdf', null, true);
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn($file);

        $this->storage->method('upload')->willReturn('/test/nocturne.pdf');
        $this->storage->method('resolvePath')->willReturn('/uploads/test/nocturne.pdf');
        $this->storage->method('resolveUri')->willReturn('/uploads/test/nocturne.pdf');

        $dispatched = [];
        $this->dispatcher->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use (&$dispatched): object {
                $dispatched[] = $event;

                return $event;
            });

        $this->handler->upload($this->metadata, $entity, 'filePath');

        self::assertInstanceOf(PreUploadEvent::class, $dispatched[0]);
        self::assertSame($entity, $dispatched[0]->entity);
        self::assertInstanceOf(PostUploadEvent::class, $dispatched[1]);
        self::assertSame($entity, $dispatched[1]->entity);

        @\unlink($tmpFile);
    }

    public function testUploadThrowsForNonFileValue(): void
    {
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'file')
            ->willReturn('not-a-file');

        $this->expectException(RuntimeException::class);

        $this->handler->upload($this->metadata, $entity, 'filePath');
    }

    public function testInjectCreatesModelFile(): void
    {
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'filePath')
            ->willReturn('/test/file.txt');

        $this->storage->method('resolvePath')
            ->with('/test/file.txt')
            ->willReturn('/var/uploads/test/file.txt');

        $this->storage->method('resolveUri')
            ->with('/test/file.txt')
            ->willReturn('/uploads/test/file.txt');

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'file', self::isInstanceOf(\ChamberOrchestra\FileBundle\Model\File::class));

        $this->handler->inject($this->metadata, $entity, 'file');
    }

    public function testInjectSetsNullWhenNoPath(): void
    {
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')
            ->with($entity, 'filePath')
            ->willReturn(null);

        $this->metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'file', null);

        $this->handler->inject($this->metadata, $entity, 'file');
    }

    public function testRemoveDispatchesEventsAndCallsStorage(): void
    {
        $entity = new \stdClass();

        $this->storage->method('resolvePath')
            ->with('/test/file.txt')
            ->willReturn('/var/uploads/test/file.txt');

        $this->storage->method('resolveUri')
            ->with('/test/file.txt')
            ->willReturn('/uploads/test/file.txt');

        $dispatched = [];
        $this->dispatcher->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use (&$dispatched): object {
                $dispatched[] = $event;

                return $event;
            });

        $this->storage->expects(self::once())
            ->method('remove')
            ->with('/var/uploads/test/file.txt');

        $this->handler->remove($entity, 'default', '/test/file.txt');

        self::assertInstanceOf(PreRemoveEvent::class, $dispatched[0]);
        self::assertSame($entity, $dispatched[0]->entity);
        self::assertInstanceOf(PostRemoveEvent::class, $dispatched[1]);
        self::assertSame($entity, $dispatched[1]->entity);
    }

    public function testRemoveReturnsEarlyForNullPath(): void
    {
        $this->dispatcher->expects(self::never())
            ->method('dispatch');

        $this->storage->expects(self::never())
            ->method('remove');

        $this->handler->remove(new \stdClass(), 'default', null);
    }

    public function testCopyToArchiveBelongsToTheOperationAndIgnoresAnExistingNamesake(): void
    {
        $root = \sys_get_temp_dir().'/file_bundle_archive_idem_'.\bin2hex(\random_bytes(4));
        \mkdir($root.'/store', 0777, true);
        \mkdir($root.'/archive/oldoperation0000000000', 0777, true);
        \file_put_contents($root.'/archive/a.txt', 'legacy archive of an older version');
        \file_put_contents($root.'/store/a.txt', 'payload');

        $resolver = new StorageResolver();
        $resolver->add('default', new \ChamberOrchestra\FileBundle\Storage\FileSystemStorage($root.'/store'));
        $handler = new Handler($resolver, $this->dispatcher, $root.'/archive');
        $op = \str_repeat('ab', 16);

        $target = $handler->copyToArchive('default', '/a.txt', $op);
        self::assertSame($root.'/archive/'.$op.'/a.txt', $target);
        self::assertSame('payload', \file_get_contents($target));
        self::assertFileExists($root.'/store/a.txt', 'copying does not remove the source');

        // repeating overwrites only its own result and leaves no partial file
        $handler->copyToArchive('default', '/a.txt', $op);
        self::assertSame(['.', '..', 'a.txt'], \scandir($root.'/archive/'.$op));
        self::assertSame('legacy archive of an older version', \file_get_contents($root.'/archive/a.txt'));

        // a source that cannot be copied is an error even though an archive of the name exists
        $this->expectException(RuntimeException::class);
        $handler->copyToArchive('default', '/missing.txt', $op);
    }

    public function testCopyToArchiveRejectsUnsafeInput(): void
    {
        $handler = new Handler(new StorageResolver(), $this->dispatcher, \sys_get_temp_dir().'/file_bundle_archive_bad');

        try {
            $handler->copyToArchive('default', '/a.txt', '../evil');
            self::fail('operation id');
        } catch (RuntimeException) {
        }

        $this->expectException(RuntimeException::class);
        $handler->copyToArchive('default', '/../a.txt', \str_repeat('ab', 16));
    }

    public function testArchiveCopiesThenRemoves(): void
    {
        $root = \sys_get_temp_dir().'/file_bundle_archive_all_'.\bin2hex(\random_bytes(4));
        \mkdir($root.'/store', 0777, true);
        \file_put_contents($root.'/store/a.txt', 'payload');

        $resolver = new StorageResolver();
        $resolver->add('default', new \ChamberOrchestra\FileBundle\Storage\FileSystemStorage($root.'/store'));
        (new Handler($resolver, $this->dispatcher, $root.'/archive'))->archive('default', '/a.txt', \str_repeat('cd', 16));

        self::assertSame('payload', \file_get_contents($root.'/archive/'.\str_repeat('cd', 16).'/a.txt'));
        self::assertFileDoesNotExist($root.'/store/a.txt');
    }

    public function testUploadRejectsActiveContentUnlessTheStorageAllowsIt(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, '<!DOCTYPE html><html><script>alert(1)</script></html>');
        $file = new UploadedFile($tmpFile, 'page.html', 'text/html', null, true);
        $entity = new \stdClass();

        $this->metadata->method('getFieldValue')->with($entity, 'file')->willReturn($file);
        $this->storage->expects(self::never())->method('upload');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('active content');

        try {
            $this->handler->upload($this->metadata, $entity, 'filePath');
        } finally {
            @\unlink($tmpFile);
        }
    }

    public function testUploadAcceptsActiveContentWhenStorageIsAllowed(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, '<!DOCTYPE html><html></html>');
        $file = new UploadedFile($tmpFile, 'page.html', 'text/html', null, true);
        $entity = new \stdClass();

        $resolver = new StorageResolver();
        $resolver->add('default', $this->storage);
        $handler = new Handler($resolver, $this->dispatcher, '/tmp/x', ['default']);

        $this->metadata->method('getFieldValue')->with($entity, 'file')->willReturn($file);
        $this->storage->expects(self::once())->method('upload')->willReturn('/test/page.html');

        $handler->upload($this->metadata, $entity, 'filePath');

        @\unlink($tmpFile);
    }

    /** @return array{Handler, StorageInterface&VersionAwareStorageInterface&MockObject, \ArrayObject<int, object>} */
    private function versionedHandler(): array
    {
        $storage = $this->createMockForIntersectionOfInterfaces([StorageInterface::class, VersionAwareStorageInterface::class]);
        $storage->method('resolvePath')->willReturnCallback(static fn (string $p): string => '/root'.$p);
        $storage->method('resolveUri')->willReturn(null);
        $resolver = new StorageResolver();
        $resolver->add('v', $storage);
        $events = new \ArrayObject();
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $e) use ($events): object {
            $events[] = $e;

            return $e;
        });

        return [new Handler($resolver, $dispatcher, \sys_get_temp_dir().'/file_bundle_archive_test'), $storage, $events];
    }

    public function testRemoveWithVersionIsConditionalAndNeverUnconditional(): void
    {
        [$handler, $storage] = $this->versionedHandler();
        $storage->expects(self::never())->method('remove');
        $storage->expects(self::once())->method('removeIfVersion')->with('/root/a.txt', 'v1')->willReturn(true);

        $handler->remove(new \stdClass(), 'v', '/a.txt', null, 'v1');
    }

    public function testLostOwnershipPropagatesAndSkipsThePostRemoveEvent(): void
    {
        [$handler, $storage, $events] = $this->versionedHandler();
        $storage->method('removeIfVersion')->willThrowException(new OwnershipLostException('replaced'));

        try {
            $handler->remove(new \stdClass(), 'v', '/a.txt', null, 'v1');
            self::fail('expected OwnershipLostException');
        } catch (OwnershipLostException) {
        }

        self::assertSame([PreRemoveEvent::class], \array_map(static fn (object $e): string => $e::class, $events->getArrayCopy()));
    }

    public function testDiscardAndCopyToArchiveUseTheConditionalOperations(): void
    {
        [$handler, $storage] = $this->versionedHandler();
        $storage->expects(self::never())->method('remove');
        $storage->expects(self::never())->method('download');
        $storage->expects(self::once())->method('removeIfVersion')->with('/root/a.txt', 'v1');
        $storage->expects(self::once())->method('downloadIfVersion')->willReturnCallback(static function (string $path, string $target, string $version): void {
            self::assertSame(['/a.txt', 'v1'], [$path, $version]);
            \file_put_contents($target, 'copy');
        });

        $target = $handler->copyToArchive('v', '/a.txt', \bin2hex(\random_bytes(8)), 'v1');
        $handler->discard('v', '/a.txt', 'v1');

        self::assertSame('copy', \file_get_contents($target));
        \unlink($target);
    }

    public function testCopyToArchiveLeavesNothingWhenTheObjectWasReplaced(): void
    {
        [$handler, $storage] = $this->versionedHandler();
        $storage->method('downloadIfVersion')->willReturnCallback(static function (string $path, string $target): void {
            \file_put_contents($target, 'replacement');

            throw new OwnershipLostException('replaced');
        });
        $id = \bin2hex(\random_bytes(8));

        try {
            $handler->copyToArchive('v', '/a.txt', $id, 'v1');
            self::fail('expected OwnershipLostException');
        } catch (OwnershipLostException) {
        }

        self::assertSame([], \glob(\sys_get_temp_dir().'/file_bundle_archive_test/'.$id.'/*') ?: []);
    }

    public function testStorageWithoutVersionCapabilityKeepsTheUnconditionalRemoval(): void
    {
        $this->storage->method('resolvePath')->willReturn('/root/a.txt');
        $this->storage->expects(self::once())->method('remove')->with('/root/a.txt');

        self::assertFalse($this->handler->isVersioned('default'));
        self::assertNull($this->handler->version('default', '/a.txt'));
        $this->handler->discard('default', '/a.txt', 'ignored');
    }
}
