<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\FileBundle\Command\OutboxProcessCommand;
use ChamberOrchestra\FileBundle\Events\PostRemoveEvent;
use ChamberOrchestra\FileBundle\Events\PreRemoveEvent;
use ChamberOrchestra\FileBundle\Model\File;
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Fixtures\Entity\NonUploadableEntity;
use Tests\Fixtures\Entity\UploadableEntity;
use Tests\Fixtures\Entity\UploadableKeepEntity;
use Tests\Fixtures\Entity\UploadableOriginEntity;

class FileSubscriberLifecycleTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private string $uploadPath;

    /** @var class-string<TestKernel> */
    private static string $kernelClass = TestKernel::class;

    protected static function getKernelClass(): string
    {
        return self::$kernelClass;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get('doctrine.orm.entity_manager');
        $this->uploadPath = \realpath(\sys_get_temp_dir()).'/file_bundle_test';

        if (!\is_dir($this->uploadPath)) {
            \mkdir($this->uploadPath, 0777, true);
        }

        $schemaTool = new SchemaTool($this->em);
        $classes = $this->em->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($classes);
        $schemaTool->createSchema($classes);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::$kernelClass = TestKernel::class;
        static::$class = null;
        $this->removeDirectory($this->uploadPath);
    }

    public function testPersistUploadsFileAndSetsPath(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, 'file content');

        $entity = new UploadableEntity();
        $entity->setFile(new UploadedFile($tmpFile, 'document.txt', 'text/plain', null, true));

        $this->em->persist($entity);
        $this->em->flush();

        self::assertNotNull($entity->getFilePath());
        self::assertStringStartsWith('/test/', $entity->getFilePath());

        $uploadedFilePath = $this->uploadPath.$entity->getFilePath();
        self::assertFileExists($uploadedFilePath);
    }

    public function testPostLoadInjectsFileObject(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, 'file content');

        $entity = new UploadableEntity();
        $entity->setFile(new UploadedFile($tmpFile, 'document.txt', 'text/plain', null, true));

        $this->em->persist($entity);
        $this->em->flush();

        $id = $entity->getId();

        $this->em->clear();

        $loaded = $this->em->find(UploadableEntity::class, $id);
        self::assertNotNull($loaded);

        $file = $loaded->getFile();
        self::assertInstanceOf(File::class, $file);
        self::assertNotNull($file->getUri());
        self::assertStringStartsWith('/uploads/', $file->getUri());
    }

    public function testUpdateReplacesFileAndRemovesOld(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, 'original content');

        $entity = new UploadableEntity();
        $entity->setFile(new UploadedFile($tmpFile, 'original.txt', 'text/plain', null, true));

        $this->em->persist($entity);
        $this->em->flush();

        $oldPath = $entity->getFilePath();
        $oldFullPath = $this->uploadPath.$oldPath;
        self::assertFileExists($oldFullPath);

        $newTmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($newTmpFile, 'new content');

        $entity->setFile(new UploadedFile($newTmpFile, 'replacement.txt', 'text/plain', null, true));
        $this->em->flush();

        self::assertNotSame($oldPath, $entity->getFilePath());
        self::assertFileDoesNotExist($oldFullPath);

        $newFullPath = $this->uploadPath.$entity->getFilePath();
        self::assertFileExists($newFullPath);
    }

    public function testDeleteEntityRemovesFile(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, 'content to delete');

        $entity = new UploadableEntity();
        $entity->setFile(new UploadedFile($tmpFile, 'delete-me.txt', 'text/plain', null, true));

        $this->em->persist($entity);
        $this->em->flush();

        $filePath = $this->uploadPath.$entity->getFilePath();
        self::assertFileExists($filePath);

        $this->em->remove($entity);
        $this->em->flush();

        self::assertFileDoesNotExist($filePath);
    }

    public function testDeleteDoesNotRemoveAFileThatReplacedTheOriginalInAPreRemoveListener(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, 'content to delete');
        $entity = new UploadableEntity();
        $entity->setFile(new UploadedFile($tmpFile, 'delete-me.txt', 'text/plain', null, true));
        $this->em->persist($entity);
        $this->em->flush();
        $filePath = $this->uploadPath.$entity->getFilePath();

        self::getContainer()->get('event_dispatcher')->addListener(PreRemoveEvent::class, static function () use ($filePath): void {
            \unlink($filePath);
            \file_put_contents($filePath, 'someone else stored this under the name');
        });
        $this->em->remove($entity);
        $this->em->flush();

        self::assertSame('someone else stored this under the name', \file_get_contents($filePath));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.Outbox::TABLE));
    }

    public function testDeleteWithBehaviourKeepPreservesFile(): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, 'keep me');

        $entity = new UploadableKeepEntity();
        $entity->setFile(new UploadedFile($tmpFile, 'keep-me.txt', 'text/plain', null, true));

        $this->em->persist($entity);
        $this->em->flush();

        $filePath = $this->uploadPath.$entity->getFilePath();
        self::assertFileExists($filePath);

        $this->em->remove($entity);
        $this->em->flush();

        self::assertFileExists($filePath);
    }

    public function testNonUploadableEntityIsIgnored(): void
    {
        $entity = new NonUploadableEntity();
        $entity->setName('test');

        $this->em->persist($entity);
        $this->em->flush();

        self::assertNotNull($entity->getId());

        $this->em->clear();

        $loaded = $this->em->find(NonUploadableEntity::class, $entity->getId());
        self::assertNotNull($loaded);
        self::assertSame('test', $loaded->getName());
    }

    private function persistWithFile(string $content, string $name = 'original.txt', string $class = UploadableEntity::class): UploadableEntity|UploadableOriginEntity
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, $content);

        $entity = new $class();
        $entity->setFile(new UploadedFile($tmpFile, $name, 'text/plain', null, true));
        $this->em->persist($entity);
        $this->em->flush();

        return $entity;
    }

    private function replaceFile(UploadableEntity|UploadableOriginEntity $entity, string $content, string $name = 'replacement.txt'): void
    {
        $tmpFile = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmpFile, $content);
        $entity->setFile(new UploadedFile($tmpFile, $name, 'text/plain', null, true));
    }

    private function outboxRows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox');
    }

    public function testRollbackOfOuterTransactionKeepsOldFile(): void
    {
        $entity = $this->persistWithFile('original');
        $oldFullPath = $this->uploadPath.$entity->getFilePath();

        $this->em->beginTransaction();
        $this->replaceFile($entity, 'new');
        $this->em->flush();
        // still inside the outer transaction: the old file must not be touched
        self::assertFileExists($oldFullPath);
        $this->em->rollback();

        self::assertFileExists($oldFullPath);
        self::assertSame(0, $this->outboxRows(), 'rolled-back transaction leaves no pending cleanup');

        // a later unrelated flush must not delete the old file (no stale pending operations)
        $other = new NonUploadableEntity();
        $other->setName('x');
        $this->em->persist($other);
        $this->em->flush();
        self::assertFileExists($oldFullPath);
    }

    public function testWorkerOnlyModeKeepsTheOldFileUntilTheCommandRuns(): void
    {
        $entity = $this->persistWithFile('original');
        $oldFullPath = $this->uploadPath.$entity->getFilePath();

        self::$kernelClass = WorkerOnlyKernel::class;
        static::$class = null;
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $entity = $this->em->find(UploadableEntity::class, $entity->getId());

        $this->replaceFile($entity, 'new');
        $this->em->flush();

        self::assertFileExists($oldFullPath);
        self::assertFileExists($this->uploadPath.$entity->getFilePath());
        self::assertSame(1, $this->outboxRows());

        $tester = new CommandTester(self::getContainer()->get(OutboxProcessCommand::class));
        $tester->execute([]);

        self::assertStringContainsString('Processed 1', $tester->getDisplay());
        self::assertFileDoesNotExist($oldFullPath);
        self::assertSame(0, $this->outboxRows());
    }

    public function testCommitOfOuterTransactionAllowsCleanup(): void
    {
        $entity = $this->persistWithFile('original');
        $oldFullPath = $this->uploadPath.$entity->getFilePath();

        $this->em->beginTransaction();
        $this->replaceFile($entity, 'new');
        $this->em->flush();
        self::assertFileExists($oldFullPath);
        $this->em->commit();

        self::assertSame(1, $this->outboxRows());
        $outbox = self::getContainer()->get(Outbox::class);
        self::assertSame(1, $outbox->drain($this->em->getConnection()));

        self::assertFileDoesNotExist($oldFullPath);
        self::assertSame(0, $this->outboxRows());
        // repeated processing is safe
        self::assertSame(0, $outbox->drain($this->em->getConnection()));
    }

    public function testFailedFlushLeavesNoStalePendingOperations(): void
    {
        $entity = $this->persistWithFile('original');
        $oldFullPath = $this->uploadPath.$entity->getFilePath();

        $listener = new class {
            public bool $fail = true;

            public function postUpdate(): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('boom');
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::postUpdate, $listener);

        $this->replaceFile($entity, 'new');
        try {
            $this->em->flush();
            self::fail('flush must fail');
        } catch (\RuntimeException) {
        }
        $listener->fail = false;

        self::assertFileExists($oldFullPath);
        self::assertSame(0, $this->outboxRows());

        // a failed flush closes the EntityManager: continue with a fresh one
        $this->em = self::getContainer()->get('doctrine')->resetManager();

        $other = new NonUploadableEntity();
        $other->setName('x');
        $this->em->persist($other);
        $this->em->flush();
        self::assertFileExists($oldFullPath);
    }

    public function testConcurrentDrainersClaimARowOnce(): void
    {
        $entity = $this->persistWithFile('original');
        $oldFullPath = $this->uploadPath.$entity->getFilePath();

        $this->em->beginTransaction();
        $this->replaceFile($entity, 'new');
        $this->em->flush();
        $this->em->commit();
        self::assertSame(1, $this->outboxRows());

        // a second, independent connection (as another worker process) that has claimed the row
        $params = $this->em->getConnection()->getParams();
        if ('pdo_sqlite' === ($params['driver'] ?? null)) {
            self::markTestSkipped('needs a shared database (set FILE_TEST_DB_URL to PostgreSQL)');
        }
        $other = \Doctrine\DBAL\DriverManager::getConnection($params);
        $other->executeStatement('UPDATE chamber_file_outbox SET locked_until = ?', [\time() + 300]);

        $outbox = self::getContainer()->get(Outbox::class);
        self::assertSame(0, $outbox->drain($this->em->getConnection()), 'a claimed row is not processed twice');
        self::assertFileExists($oldFullPath);

        // lease expired (worker crashed): the row is picked up again
        $other->executeStatement('UPDATE chamber_file_outbox SET locked_until = 0');
        self::assertSame(1, $outbox->drain($this->em->getConnection()));
        self::assertFileDoesNotExist($oldFullPath);
        $other->close();
    }

    public function testStorageFailureIsRetried(): void
    {
        $entity = $this->persistWithFile('original');
        $oldPath = $entity->getFilePath();
        $oldFullPath = $this->uploadPath.$oldPath;

        $resolver = self::getContainer()->get(StorageResolver::class);
        $real = $resolver->get('default');
        $resolver->add('default', new class($real) implements StorageInterface {
            public bool $failing = true;

            public function __construct(private readonly StorageInterface $inner)
            {
            }

            public function upload(\Symfony\Component\HttpFoundation\File\File $file, \ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface $namingStrategy, string $prefix = ''): string
            {
                return $this->inner->upload($file, $namingStrategy, $prefix);
            }

            public function remove(string $resolvedPath): bool
            {
                if ($this->failing) {
                    $this->failing = false;
                    throw new \RuntimeException('storage down');
                }

                return $this->inner->remove($resolvedPath);
            }

            public function resolvePath(string $path): string
            {
                return $this->inner->resolvePath($path);
            }

            public function resolveRelativePath(string $path, string $prefix = ''): string
            {
                return $this->inner->resolveRelativePath($path, $prefix);
            }

            public function resolveUri(string $path): ?string
            {
                return $this->inner->resolveUri($path);
            }

            public function download(string $relativePath, string $targetPath): void
            {
                $this->inner->download($relativePath, $targetPath);
            }
        });

        $this->replaceFile($entity, 'new');
        $this->em->flush();

        // storage failed: the file survives, the operation is kept for retry and the error recorded
        self::assertFileExists($oldFullPath);
        self::assertSame(1, $this->outboxRows());
        $row = $this->em->getConnection()->fetchAssociative('SELECT attempts, last_error FROM chamber_file_outbox');
        self::assertSame(1, (int) $row['attempts']);
        self::assertStringContainsString('storage down', (string) $row['last_error']);

        $outbox = self::getContainer()->get(Outbox::class);
        // not due yet (backoff)
        self::assertSame(0, $outbox->drain($this->em->getConnection()));
        self::assertSame(1, $outbox->drain($this->em->getConnection(), \time() + 86400));
        self::assertFileDoesNotExist($oldFullPath);
        self::assertSame(0, $this->outboxRows());
    }

    public function testRetriedCleanupDoesNotDeleteANewerFileThatReusedTheName(): void
    {
        $entity = $this->persistWithFile('original', 'doc.pdf', UploadableOriginEntity::class);
        $oldPath = $entity->getFilePath();

        $dispatcher = self::getContainer()->get('event_dispatcher');
        $fail = true;
        $dispatcher->addListener(PostRemoveEvent::class, static function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('listener down');
            }
        });

        $this->replaceFile($entity, 'new', 'other.pdf');
        $this->em->flush();
        // the old file is gone, the PostRemove listener threw: the row stays for retry
        self::assertFileDoesNotExist($this->uploadPath.$oldPath);
        self::assertSame(1, $this->outboxRows());

        // another upload takes the freed name
        $other = $this->persistWithFile('newer', 'doc.pdf', UploadableOriginEntity::class);
        self::assertSame($oldPath, $other->getFilePath());

        $fail = false;
        self::getContainer()->get(Outbox::class)->drain($this->em->getConnection(), \time() + 86400);

        self::assertFileExists($this->uploadPath.$oldPath, 'the retry must not delete the newer file');
        self::assertSame(0, $this->outboxRows());
    }

    public function testRolledBackRowsAreForgottenByTheOutbox(): void
    {
        $entity = $this->persistWithFile('original');
        $outbox = self::getContainer()->get(Outbox::class);

        $this->em->beginTransaction();
        $this->replaceFile($entity, 'new');
        $this->em->flush();
        $this->em->rollback();
        $outbox->drainWritten();

        self::assertSame([], (new \ReflectionProperty($outbox, 'entities'))->getValue($outbox));
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        $items = \scandir($dir);
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            \is_dir($path) ? $this->removeDirectory($path) : \unlink($path);
        }
        \rmdir($dir);
    }
}
