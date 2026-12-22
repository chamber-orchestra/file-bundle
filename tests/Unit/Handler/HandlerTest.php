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
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class HandlerTest extends TestCase
{
    private function handler(?StorageInterface $storage = null, ?EventDispatcherInterface $dispatcher = null): Handler
    {
        $resolver = new StorageResolver();
        $resolver->add('default', $storage ?? $this->createStub(StorageInterface::class));

        return new Handler($resolver, $dispatcher ?? $this->createStub(EventDispatcherInterface::class), \sys_get_temp_dir().'/file_bundle_archive_test');
    }

    private function metadata(object $entity, string $field, mixed $value, bool $configured = true): ExtensionMetadataInterface&MockObject
    {
        $config = new UploadableConfiguration(new Uploadable(prefix: 'test'));
        $config->mapField('file', ['upload' => true, 'mappedBy' => 'filePath']);
        $config->mapField('filePath', ['inversedBy' => 'file']);

        $metadata = $this->createMock(ExtensionMetadataInterface::class);
        $metadata->expects($configured ? self::once() : self::never())
            ->method('getConfiguration')
            ->with(UploadableConfiguration::class)
            ->willReturn($config);
        $metadata->expects(self::once())
            ->method('getFieldValue')
            ->with($entity, $field)
            ->willReturn($value);

        return $metadata;
    }

    public function testNotifySetsRelativePath(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new File($tmpFile);
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', $file);

        $storage->expects(self::once())->method('resolveRelativePath')
            ->willReturn('/test/file.txt');

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', '/test/file.txt');

        $this->handler($storage)->notify($metadata, $entity, 'file');

        \unlink($tmpFile);
    }

    public function testNotifySetsNullWhenNoFile(): void
    {
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', null);

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', null);

        $this->handler()->notify($metadata, $entity, 'file');
    }

    public function testNotifyIgnoresNonFileValues(): void
    {
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', 'string-value', configured: false);

        $metadata->expects(self::never())
            ->method('setFieldValue');

        $this->handler()->notify($metadata, $entity, 'file');
    }

    public function testUpdateSetsPathFromInversedBy(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new File($tmpFile);
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', $file);

        $storage->expects(self::once())->method('resolveRelativePath')
            ->willReturn('/test/file.txt');

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', '/test/file.txt');

        $this->handler($storage)->update($metadata, $entity, 'filePath');

        \unlink($tmpFile);
    }

    public function testUpdateSetsNullWhenFileIsNull(): void
    {
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', null);

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'filePath', null);

        $this->handler()->update($metadata, $entity, 'filePath');
    }

    public function testUploadDelegatesToStorageAndCreatesModelFile(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new UploadedFile($tmpFile, 'original.txt', 'text/plain', null, true);
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', $file);

        $storage->expects(self::once())->method('upload')
            ->willReturn('/test/hashed.txt');

        $storage->expects(self::once())->method('resolvePath')
            ->with('/test/hashed.txt')
            ->willReturn('/uploads/test/hashed.txt');

        $storage->expects(self::once())->method('resolveUri')
            ->with('/test/hashed.txt')
            ->willReturn('/uploads/test/hashed.txt');

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'file', self::isInstanceOf(\ChamberOrchestra\FileBundle\Model\File::class));

        $this->handler($storage)->upload($metadata, $entity, 'filePath');

        @\unlink($tmpFile);
    }

    public function testUploadDispatchesPreAndPostUploadEvents(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, 'content');
        $file = new UploadedFile($tmpFile, 'nocturne.pdf', 'application/pdf', null, true);
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', $file);

        $storage->expects(self::once())->method('upload')->willReturn('/test/nocturne.pdf');
        $storage->expects(self::once())->method('resolvePath')->willReturn('/uploads/test/nocturne.pdf');
        $storage->expects(self::once())->method('resolveUri')->willReturn('/uploads/test/nocturne.pdf');

        $dispatched = [];
        $dispatcher->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use (&$dispatched): object {
                $dispatched[] = $event;

                return $event;
            });

        $this->handler($storage, $dispatcher)->upload($metadata, $entity, 'filePath');

        self::assertInstanceOf(PreUploadEvent::class, $dispatched[0]);
        self::assertSame($entity, $dispatched[0]->entity);
        self::assertInstanceOf(PostUploadEvent::class, $dispatched[1]);
        self::assertSame($entity, $dispatched[1]->entity);

        @\unlink($tmpFile);
    }

    public function testUploadThrowsForNonFileValue(): void
    {
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', 'not-a-file');

        $this->expectException(RuntimeException::class);

        $this->handler()->upload($metadata, $entity, 'filePath');
    }

    public function testInjectCreatesModelFile(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'filePath', '/test/file.txt');

        $storage->expects(self::once())->method('resolvePath')
            ->with('/test/file.txt')
            ->willReturn('/var/uploads/test/file.txt');

        $storage->expects(self::once())->method('resolveUri')
            ->with('/test/file.txt')
            ->willReturn('/uploads/test/file.txt');

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'file', self::isInstanceOf(\ChamberOrchestra\FileBundle\Model\File::class));

        $this->handler($storage)->inject($metadata, $entity, 'file');
    }

    public function testInjectSetsNullWhenNoPath(): void
    {
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'filePath', null);

        $metadata->expects(self::once())
            ->method('setFieldValue')
            ->with($entity, 'file', null);

        $this->handler()->inject($metadata, $entity, 'file');
    }

    public function testRemoveDispatchesEventsAndCallsStorage(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $entity = new \stdClass();

        $storage->expects(self::once())->method('resolvePath')
            ->with('/test/file.txt')
            ->willReturn('/var/uploads/test/file.txt');

        $storage->expects(self::once())->method('resolveUri')
            ->with('/test/file.txt')
            ->willReturn('/uploads/test/file.txt');

        $dispatched = [];
        $dispatcher->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use (&$dispatched): object {
                $dispatched[] = $event;

                return $event;
            });

        $storage->expects(self::once())
            ->method('remove')
            ->with('/var/uploads/test/file.txt');

        $this->handler($storage, $dispatcher)->remove($entity, 'default', '/test/file.txt');

        self::assertInstanceOf(PreRemoveEvent::class, $dispatched[0]);
        self::assertSame($entity, $dispatched[0]->entity);
        self::assertInstanceOf(PostRemoveEvent::class, $dispatched[1]);
        self::assertSame($entity, $dispatched[1]->entity);
    }

    public function testRemoveReturnsEarlyForNullPath(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())
            ->method('dispatch');

        $storage->expects(self::never())
            ->method('remove');

        $this->handler($storage, $dispatcher)->remove(new \stdClass(), 'default', null);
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
        $handler = new Handler($resolver, $this->createStub(EventDispatcherInterface::class), $root.'/archive');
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
        $handler = new Handler(new StorageResolver(), $this->createStub(EventDispatcherInterface::class), \sys_get_temp_dir().'/file_bundle_archive_bad');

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
        (new Handler($resolver, $this->createStub(EventDispatcherInterface::class), $root.'/archive'))->archive('default', '/a.txt', \str_repeat('cd', 16));

        self::assertSame('payload', \file_get_contents($root.'/archive/'.\str_repeat('cd', 16).'/a.txt'));
        self::assertFileDoesNotExist($root.'/store/a.txt');
    }

    public function testUploadRejectsActiveContentUnlessTheStorageAllowsIt(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, '<!DOCTYPE html><html><script>alert(1)</script></html>');
        $file = new UploadedFile($tmpFile, 'page.html', 'text/html', null, true);
        $entity = new \stdClass();

        $metadata = $this->metadata($entity, 'file', $file);
        $storage->expects(self::never())->method('upload');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('active content');

        try {
            $this->handler($storage)->upload($metadata, $entity, 'filePath');
        } finally {
            @\unlink($tmpFile);
        }
    }

    public function testUploadAcceptsActiveContentWhenStorageIsAllowed(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'test');
        \file_put_contents($tmpFile, '<!DOCTYPE html><html></html>');
        $file = new UploadedFile($tmpFile, 'page.html', 'text/html', null, true);
        $entity = new \stdClass();

        $resolver = new StorageResolver();
        $resolver->add('default', $storage);
        $handler = new Handler($resolver, $this->createStub(EventDispatcherInterface::class), '/tmp/x', ['default']);

        $metadata = $this->metadata($entity, 'file', $file);
        $storage->expects(self::once())->method('upload')->willReturn('/test/page.html');

        $handler->upload($metadata, $entity, 'filePath');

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
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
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
        $storage->expects(self::once())->method('removeIfVersion')->with('/root/a.txt', 'v1')->willThrowException(new OwnershipLostException('replaced'));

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
        $storage->expects(self::once())->method('downloadIfVersion')->willReturnCallback(static function (string $path, string $target): void {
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
        $storage = $this->createMock(StorageInterface::class);
        $handler = $this->handler($storage);
        $storage->expects(self::once())->method('resolvePath')->willReturn('/root/a.txt');
        $storage->expects(self::once())->method('remove')->with('/root/a.txt');

        self::assertFalse($handler->isVersioned('default'));
        self::assertNull($handler->version('default', '/a.txt'));
        $handler->discard('default', '/a.txt', 'ignored');
    }
}
