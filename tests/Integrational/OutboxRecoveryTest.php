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
use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\FileBundle\Events\PostRemoveEvent;
use ChamberOrchestra\FileBundle\Events\PreRemoveEvent;
use ChamberOrchestra\FileBundle\EventSubscriber\OutboxDrainSubscriber;
use ChamberOrchestra\FileBundle\Handler\Handler;
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Fixtures\Entity\UploadableArchiveEntity;
use Tests\Fixtures\Entity\UploadableOriginEntity;
use Tests\Support\FlakyStorage;

/**
 * Recovery of the durable cleanup: the stages of a row (archived / removed / invalidated) survive failures and
 * restarts, and a retry never touches an object that took over the name.
 */
class OutboxRecoveryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private string $uploadPath;
    private string $archivePath;
    private FlakyStorage $storage;
    /** @var list<FileInvalidationEvent> */
    private array $invalidated = [];
    private int $invalidationFailures = 0;

    /** @var class-string<TestKernel> */
    private static string $kernelClass = TestKernel::class;

    protected static function getKernelClass(): string
    {
        return self::$kernelClass;
    }

    protected function setUp(): void
    {
        $this->boot();
        $this->uploadPath = \realpath(\sys_get_temp_dir()).'/file_bundle_test';
        $this->archivePath = \realpath(\sys_get_temp_dir()).'/file_bundle_test_archive';
        $this->removeDirectory($this->uploadPath);
        $this->removeDirectory($this->archivePath);
        \mkdir($this->uploadPath, 0777, true);

        $tool = new SchemaTool($this->em);
        $classes = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::$kernelClass = TestKernel::class;
        static::$class = null;
        $this->removeDirectory($this->uploadPath);
        $this->removeDirectory($this->archivePath);
    }

    /** boots a fresh kernel = a new process: nothing of the previous one survives but the database and the disk */
    private function boot(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get('doctrine.orm.entity_manager');

        $resolver = $container->get(StorageResolver::class);
        $this->storage = new FlakyStorage($resolver->get('default'));
        $resolver->add('default', $this->storage);

        $this->invalidated = [];
        $this->invalidationFailures = 0;
        $container->get('event_dispatcher')->addListener(FileInvalidationEvent::class, function (FileInvalidationEvent $event): void {
            if ($this->invalidationFailures > 0) {
                --$this->invalidationFailures;

                throw new \RuntimeException('purge down');
            }
            $this->invalidated[] = $event;
        });
    }

    /** a new process of the opt-in worker-only mode */
    private function bootWorkerOnly(): void
    {
        self::$kernelClass = WorkerOnlyKernel::class;
        static::$class = null; // KernelTestCase caches the kernel class
        $this->boot();
    }

    private function runWorker(): string
    {
        $tester = new CommandTester(self::getContainer()->get(OutboxProcessCommand::class));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function outbox(): Outbox
    {
        return self::getContainer()->get(Outbox::class);
    }

    private function conn(): Connection
    {
        return $this->em->getConnection();
    }

    private function persistWithFile(string $class, string $content, string $name): UploadableArchiveEntity|UploadableOriginEntity
    {
        $entity = new $class();
        $this->attach($entity, $content, $name);
        $this->em->persist($entity);
        $this->em->flush();

        return $entity;
    }

    private function attach(UploadableArchiveEntity|UploadableOriginEntity $entity, string $content, string $name): void
    {
        $tmp = \tempnam(\sys_get_temp_dir(), 'upload');
        \file_put_contents($tmp, $content);
        $entity->setFile(new UploadedFile($tmp, $name, 'text/plain', null, true));
    }

    /** @return list<string> contents of every archived file */
    private function archived(): array
    {
        $found = [];
        if (!\is_dir($this->archivePath)) {
            return $found;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->archivePath, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            $found[] = (string) \file_get_contents($file->getPathname());
        }
        \sort($found);

        return $found;
    }

    private function rows(): int
    {
        return (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox');
    }

    public function testEachClaimReadsFreshStateAndRecordsTheRemovalOnlyOnce(): void
    {
        $log = new class extends AbstractLogger {
            /** @var list<string> */
            public array $queries = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->queries[] = $context['sql'];
                }
            }
        };
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($log)]);
        $connection = DriverManager::getConnection($this->conn()->getParams(), $configuration);
        $connection->beginTransaction();
        foreach (['/one', '/two'] as $path) {
            \file_put_contents($this->uploadPath.$path, 'payload');
            $this->outbox()->enqueue($connection, Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, $path);
        }
        $connection->commit();

        $log->queries = [];
        self::assertSame(2, $this->outbox()->drain($connection));
        self::assertSame(2, $this->storage->removes);
        self::assertCount(2, $this->invalidated);
        self::assertSame(0, $this->rows());

        $sql = \implode("\n", $log->queries);
        self::assertSame(2, \substr_count($sql, 'SET locked_until ='));
        self::assertSame(2, \substr_count($sql, 'SET removed ='));
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::assertSame(2, \substr_count($sql, 'RETURNING '));
            self::assertSame(1, \substr_count($sql, 'SELECT '), 'Only the batch of candidate IDs needs a SELECT');
        }
    }

    public function testFailingNewDownloadNeverDeletesTheNewVersionBehindAnOldArchive(): void
    {
        $old = $this->persistWithFile(UploadableArchiveEntity::class, 'old', 'doc.pdf');
        $path = $old->getFilePath();
        $this->attach($old, 'other', 'other.pdf');
        $this->em->flush(); // archives and removes "old"; its archive stays
        self::assertSame(['old'], $this->archived());

        // the freed name is taken by the new version
        $new = $this->persistWithFile(UploadableArchiveEntity::class, 'new', 'doc.pdf');
        self::assertSame($path, $new->getFilePath());

        $this->storage->failDownload = 1;
        $this->attach($new, 'third', 'third.pdf');
        $this->em->flush();

        self::assertSame('new', \file_get_contents($this->uploadPath.$path), 'the new source must survive a failed copy');
        self::assertSame(['old'], $this->archived(), 'no partial file, the old archive is not taken for the copy');
        self::assertSame(1, $this->rows(), 'the task stays for a retry');

        self::assertSame(1, $this->outbox()->drain($this->conn(), \time() + 86400));
        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(['new', 'old'], $this->archived());
        self::assertSame(0, $this->rows());
    }

    public function testCopyDoneButRemovalFailingIsFinishedByTheRetryWithoutCopyingAgain(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'payload', 'doc.pdf');
        $path = $e->getFilePath();

        $this->storage->failRemove = 1;
        $this->attach($e, 'other', 'other.pdf');
        $this->em->flush();

        self::assertFileExists($this->uploadPath.$path);
        self::assertSame(['payload'], $this->archived());
        self::assertSame(1, $this->rows());
        self::assertSame(1, $this->storage->downloads);

        self::assertSame(1, $this->outbox()->drain($this->conn(), \time() + 86400));
        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(1, $this->storage->downloads, 'the finished copy is not repeated');
        self::assertSame(['payload'], $this->archived());
        self::assertSame(0, $this->rows());
    }

    public function testRestartBetweenCopyAndRemovalIsFinishedByTheCommand(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'payload', 'doc.pdf');
        $path = $e->getFilePath();
        $this->storage->failRemove = 1;
        $this->attach($e, 'other', 'other.pdf');
        $this->em->flush();
        self::assertFileExists($this->uploadPath.$path);

        $this->boot(); // another process
        $this->conn()->executeStatement('UPDATE chamber_file_outbox SET available_at = 0');
        $tester = new CommandTester(self::getContainer()->get(OutboxProcessCommand::class));
        $tester->execute([]);

        self::assertStringContainsString('Processed 1', $tester->getDisplay());
        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(0, $this->storage->downloads, 'the new process does not copy again');
        self::assertSame(['payload'], $this->archived());
        self::assertSame(1, \count($this->invalidated));
        self::assertSame(0, $this->rows());
    }

    public function testNewObjectThatTookTheNameBetweenAttemptsIsNotRemoved(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'old', 'doc.pdf');
        $path = $e->getFilePath();
        $this->storage->failRemove = 1;
        $this->attach($e, 'other', 'other.pdf');
        $this->em->flush();
        self::assertFileExists($this->uploadPath.$path);

        // a different object is stored under the same name before the retry
        \unlink($this->uploadPath.$path);
        \file_put_contents($this->uploadPath.$path, 'newer and longer content');

        $this->outbox()->drain($this->conn(), \time() + 86400);

        self::assertSame('newer and longer content', \file_get_contents($this->uploadPath.$path));
        self::assertSame(0, $this->rows());
    }

    public function testTwoProcessorsOfTheSameRowFinishCleanly(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'payload', 'doc.pdf');
        $path = $e->getFilePath();
        $this->storage->failRemove = 1;
        $this->attach($e, 'other', 'other.pdf');
        $this->em->flush();

        // the lease of the first processor "expires": a second one takes the row over in the middle of the copy
        $later = \time() + 86400;
        $this->storage->onDownload = function () use ($later): void {
            $this->storage->onDownload = null;
            $this->outbox()->drain($this->conn(), $later + 1000);
        };
        $this->outbox()->drain($this->conn(), $later);

        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(['payload'], $this->archived());
        self::assertSame(0, $this->rows());
    }

    public function testRemovalIsNotDoneUntilTheInvalidationSucceeded(): void
    {
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();
        $this->invalidationFailures = 1;
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();

        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(1, $this->rows(), 'not complete: the derived data was not invalidated');
        $row = $this->conn()->fetchAssociative('SELECT removed, invalidated FROM chamber_file_outbox');
        self::assertSame([1, 0], [(int) $row['removed'], (int) $row['invalidated']]);

        // retry in "another process": no entity, the file is already gone and a newer object holds the name
        $this->boot();
        \file_put_contents($this->uploadPath.$path, 'newer');
        self::assertSame(1, $this->outbox()->drain($this->conn(), \time() + 86400));

        self::assertSame('newer', \file_get_contents($this->uploadPath.$path));
        self::assertCount(1, $this->invalidated);
        self::assertSame($path, $this->invalidated[0]->relativePath);
        self::assertSame('/uploads'.$path, $this->invalidated[0]->resolvedUri);
        self::assertSame(0, $this->rows());
    }

    public function testFailedRemovalIsRetriedWithoutEntityAndInvalidatesOnce(): void
    {
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();
        $this->storage->failRemove = 1;
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();
        self::assertFileExists($this->uploadPath.$path);
        self::assertSame([], $this->invalidated);

        $this->boot();
        self::assertSame(1, $this->outbox()->drain($this->conn(), \time() + 86400));

        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertCount(1, $this->invalidated);
        self::assertSame(0, $this->rows());
        // redelivery of a finished row does nothing more
        self::assertSame(0, $this->outbox()->drain($this->conn(), \time() + 86400));
        self::assertCount(1, $this->invalidated);
    }

    public function testRolledBackTransactionPublishesNoInvalidation(): void
    {
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $this->em->beginTransaction();
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();
        $this->em->rollback();
        $this->outbox()->drainWritten();

        self::assertSame([], $this->invalidated);
        self::assertSame(0, $this->rows());
    }

    public function testQueueLargerThanOneBatchIsCompletedByTheCommandEvenWhenTheFirstBatchFails(): void
    {
        $outbox = $this->outbox();
        $this->conn()->beginTransaction();
        for ($i = 0; $i < 150; ++$i) {
            \file_put_contents($this->uploadPath.'/f'.$i, 'x');
            $outbox->enqueue($this->conn(), Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/f'.$i);
        }
        $this->conn()->commit();
        // portable SQL: the queue order follows the number in the path
        foreach ($this->conn()->fetchAllKeyValue('SELECT id, path FROM chamber_file_outbox') as $id => $path) {
            $this->conn()->executeStatement('UPDATE chamber_file_outbox SET created_at = ? WHERE id = ?', [(int) \substr((string) $path, 2), $id]);
        }

        $this->storage->failRemove = 100; // the whole first batch fails
        $tester = new CommandTester(self::getContainer()->get(OutboxProcessCommand::class));
        $tester->execute([]);

        self::assertStringContainsString('Processed 50', $tester->getDisplay());
        self::assertSame(100, $this->rows());
        self::assertSame(100, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox WHERE attempts = 1'));

        $this->conn()->executeStatement('UPDATE chamber_file_outbox SET available_at = 0');
        $tester->execute([]);
        self::assertStringContainsString('Processed 100', $tester->getDisplay());
        self::assertSame(0, $this->rows());
        self::assertCount(150, $this->invalidated);
    }

    /** @return array{string, string, string} ids of the two rows (r0 first in the queue) and the path of the second */
    private function twoPendingArchiveRows(): array
    {
        $e0 = $this->persistWithFile(UploadableArchiveEntity::class, 'zero', 'zero.pdf');
        $e1 = $this->persistWithFile(UploadableArchiveEntity::class, 'one', 'doc.pdf');
        $path1 = $e1->getFilePath();
        $this->storage->failRemove = 2;
        $this->attach($e0, 'x', 'x.pdf');
        $this->attach($e1, 'y', 'y.pdf');
        $this->em->flush();
        self::assertSame(2, $this->rows());
        $r0 = (string) $this->conn()->fetchOne('SELECT id FROM chamber_file_outbox WHERE path <> ?', [$path1]);
        $r1 = (string) $this->conn()->fetchOne('SELECT id FROM chamber_file_outbox WHERE path = ?', [$path1]);
        $this->conn()->executeStatement('UPDATE chamber_file_outbox SET created_at = 1 WHERE id = ?', [$r0]);
        $this->conn()->executeStatement('UPDATE chamber_file_outbox SET created_at = 2 WHERE id = ?', [$r1]);
        $this->conn()->executeStatement('UPDATE chamber_file_outbox SET archived = 0, removed = 0, available_at = 0, locked_until = 0, attempts = 0');

        return [$r0, $r1, $path1];
    }

    public function testRowProcessedByAnotherProcessorAfterTheSnapshotIsNotClaimedAgainBeforeItsBackoffEnds(): void
    {
        [, , $path1] = $this->twoPendingArchiveRows();
        $now = \time() + 86400;
        $fired = false;
        self::getContainer()->get('event_dispatcher')->addListener(FileInvalidationEvent::class, function (FileInvalidationEvent $ev) use (&$fired, $path1, $now): void {
            if ($fired || $ev->relativePath === $path1) {
                return;
            }
            $fired = true;
            // another processor works on the second row (its snapshot is already loaded here) and fails: backoff
            $this->invalidationFailures = 1;
            $this->outbox()->drain($this->conn(), $now);
            \file_put_contents($this->uploadPath.$path1, 'BRAND NEW OBJECT');
        }, 100);

        $this->outbox()->drain($this->conn(), $now);

        self::assertSame('BRAND NEW OBJECT', \file_get_contents($this->uploadPath.$path1));
    }

    public function testRowIsProcessedFromItsFreshStateAfterTheClaim(): void
    {
        [, $r1, $path1] = $this->twoPendingArchiveRows();
        $now = \time() + 86400;
        $fired = false;
        self::getContainer()->get('event_dispatcher')->addListener(FileInvalidationEvent::class, function (FileInvalidationEvent $ev) use (&$fired, $r1, $path1): void {
            if ($fired || $ev->relativePath === $path1) {
                return;
            }
            $fired = true;
            // the second row was finished (removed) by a processor whose lease expired; a new object took the name
            $this->conn()->executeStatement("UPDATE chamber_file_outbox SET version = '', removed = 1, archived = 1 WHERE id = ?", [$r1]);
            \file_put_contents($this->uploadPath.$path1, 'BRAND NEW OBJECT');
        }, 100);

        $this->outbox()->drain($this->conn(), $now);

        self::assertSame('BRAND NEW OBJECT', \file_get_contents($this->uploadPath.$path1));
        self::assertSame(0, $this->rows());
    }

    public function testVersionIsRecordedAtEnqueueSoAnObjectThatTookTheNameBeforeTheFirstAttemptIsKept(): void
    {
        \file_put_contents($this->uploadPath.'/f1', 'old');
        $this->conn()->beginTransaction();
        $this->outbox()->enqueue($this->conn(), Outbox::ARCHIVE, 'default', new \stdClass(), \stdClass::class, '/f1');
        $this->conn()->commit();
        self::assertNotNull($this->conn()->fetchOne('SELECT version FROM chamber_file_outbox'));

        // the process died before the first attempt; the old file is replaced outside the outbox
        \unlink($this->uploadPath.'/f1');
        \file_put_contents($this->uploadPath.'/f1', 'a different and longer object');

        self::assertSame(1, $this->outbox()->drain($this->conn(), \time() + 86400));

        self::assertSame('a different and longer object', \file_get_contents($this->uploadPath.'/f1'));
        self::assertSame([], $this->archived(), 'the newer object is not archived either');
        self::assertSame(0, $this->rows());
        self::assertCount(1, $this->invalidated);
    }

    private function replace(string $path, string $content): void
    {
        \unlink($path);
        \file_put_contents($path, $content);
    }

    public function testFailedVersionLookupNeverLetsALaterReplacementBeTakenForTheOriginal(): void
    {
        \file_put_contents($this->uploadPath.'/f1', 'original');
        $this->storage->failVersion = 1; // the HEAD/stat at enqueue fails: the original is unidentified
        $this->conn()->beginTransaction();
        $this->outbox()->enqueue($this->conn(), Outbox::ARCHIVE, 'default', new \stdClass(), \stdClass::class, '/f1');
        $this->conn()->commit();
        self::assertSame(Outbox::VERSION_UNKNOWN, $this->conn()->fetchOne('SELECT version FROM chamber_file_outbox'));

        $this->replace($this->uploadPath.'/f1', 'a replacement that appeared later');
        $this->outbox()->drainAll($this->conn(), \time() + 86400);

        self::assertSame('a replacement that appeared later', \file_get_contents($this->uploadPath.'/f1'));
        self::assertSame([], $this->archived(), 'the replacement is not archived');
        self::assertSame(0, $this->rows());
        self::assertCount(1, $this->invalidated);
    }

    public function testMissingObjectAtEnqueueIsRecordedAsNothingStored(): void
    {
        $this->conn()->beginTransaction();
        $this->outbox()->enqueue($this->conn(), Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/nope');
        $this->conn()->commit();
        self::assertSame('', $this->conn()->fetchOne('SELECT version FROM chamber_file_outbox'));

        \file_put_contents($this->uploadPath.'/nope', 'appeared later');
        $this->outbox()->drain($this->conn(), \time() + 86400);

        self::assertSame('appeared later', \file_get_contents($this->uploadPath.'/nope'));
    }

    public function testReplacementMadeByAPreRemoveListenerIsNotRemoved(): void
    {
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'original', 'a.txt');
        $path = $e->getFilePath();
        $post = 0;
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(PreRemoveEvent::class, function () use ($path): void {
            $this->replace($this->uploadPath.$path, 'replaced between the check and the removal');
        });
        $dispatcher->addListener(PostRemoveEvent::class, static function () use (&$post): void {
            ++$post;
        });
        $this->attach($e, 'other', 'b.txt');
        $this->em->flush();

        self::assertSame('replaced between the check and the removal', \file_get_contents($this->uploadPath.$path));
        self::assertSame(0, $post, 'nothing was removed');
        self::assertSame(0, $this->rows());
        self::assertCount(1, $this->invalidated);
    }

    public function testReplacementBetweenTheCheckAndTheArchiveDownloadIsNeitherArchivedNorRemoved(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'original', 'doc.pdf');
        $path = $e->getFilePath();
        $this->storage->onDownload = function () use ($path): void {
            $this->storage->onDownload = null;
            $this->replace($this->uploadPath.$path, 'replacement during the download');
        };
        $this->attach($e, 'other', 'other.pdf');
        $this->em->flush();

        self::assertSame('replacement during the download', \file_get_contents($this->uploadPath.$path));
        self::assertSame([], $this->archived());
        self::assertSame([], \glob($this->archivePath.'/*/*/*.part') ?: []);
        self::assertSame(0, $this->rows());
    }

    public function testCrashAfterTheRemovalBeforeItWasRecordedDoesNotRemoveALaterReplacement(): void
    {
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'original', 'a.txt');
        $path = $e->getFilePath();
        $this->storage->failRemove = 1;
        $this->attach($e, 'other', 'b.txt');
        $this->em->flush();
        self::assertSame(1, $this->rows());

        // the removal went through but the process died before the row said so; a replacement took the name
        \unlink($this->uploadPath.$path);
        \file_put_contents($this->uploadPath.$path, 'replacement');
        $this->boot();
        self::assertSame(1, $this->outbox()->drain($this->conn(), \time() + 86400));

        self::assertSame('replacement', \file_get_contents($this->uploadPath.$path));
        self::assertSame(0, $this->rows());
    }

    public function testDuplicateDeliveryAndAnExpiredLeaseNeverRemoveAReplacement(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'original', 'doc.pdf');
        $path = $e->getFilePath();
        $this->storage->failDownload = 1;
        $this->attach($e, 'other', 'other.pdf');
        $this->em->flush();

        // processor A copies, then its lease expires; B finishes the row; a replacement takes the name; A resumes
        $later = \time() + 86400;
        $this->storage->onDownload = function () use ($later, $path): void {
            $this->storage->onDownload = null;
            $this->outbox()->drain($this->conn(), $later + 1000);
            \file_put_contents($this->uploadPath.$path, 'replacement');
        };
        $this->outbox()->drain($this->conn(), $later);

        self::assertSame('replacement', \file_get_contents($this->uploadPath.$path));
        self::assertSame(['original'], $this->archived());
        self::assertSame(0, $this->rows());
        self::assertSame(0, $this->outbox()->drain($this->conn(), $later + 5000), 'a duplicate delivery finds nothing');
    }

    public function testArchiveRowWhoseSourceIsMissingCompletesInsteadOfRetryingForever(): void
    {
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'one', 'doc.pdf');
        $path = $e->getFilePath();
        $this->storage->failRemove = 1;
        \unlink($this->uploadPath.$path);
        $this->attach($e, 'y', 'y.pdf');
        $this->em->flush();
        $this->outbox()->drainAll($this->conn(), \time() + 86400);

        self::assertSame(0, $this->rows());
        self::assertSame([], $this->archived());
        self::assertCount(1, $this->invalidated);
    }

    public function testRequestPathDrainHandlesMoreThanOneBatch(): void
    {
        // the production 5 s request budget depends on the speed of the machine; the test checks the batch logic only
        $outbox = new Outbox(self::getContainer()->get(Handler::class), null, 3600.0);
        $this->conn()->beginTransaction();
        for ($i = 0; $i < 130; ++$i) {
            \file_put_contents($this->uploadPath.'/f'.$i, 'x');
            $outbox->enqueue($this->conn(), Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/f'.$i);
        }
        $this->conn()->commit();
        $outbox->drainWritten();

        self::assertSame(0, $this->rows());
        self::assertCount(130, $this->invalidated);
    }

    public function testExpiredRequestBudgetLeavesAllRowsForTheWorker(): void
    {
        $outbox = new Outbox(self::getContainer()->get(Handler::class), null, 0.0);
        $this->conn()->beginTransaction();
        for ($i = 0; $i < 2; ++$i) {
            \file_put_contents($this->uploadPath.'/f'.$i, 'x');
            $outbox->enqueue($this->conn(), Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/f'.$i);
        }
        $this->conn()->commit();
        $outbox->drainWritten();

        self::assertSame(2, $this->rows());
        self::assertSame(0, $this->storage->removes);
        self::assertSame(0, $outbox->drainAll($this->conn(), maxRows: -1));
        self::assertSame(2, $outbox->drainAll($this->conn()));
    }

    public static function firstRemovalOutcomes(): iterable
    {
        yield 'completed' => [0];
        yield 'rescheduled' => [1];
    }

    #[DataProvider('firstRemovalOutcomes')]
    public function testDrainChecksTheDeadlineBeforeTheNextClaim(int $failures): void
    {
        $outbox = $this->outbox();
        $connection = $this->conn();
        $connection->beginTransaction();
        for ($i = 0; $i < 3; ++$i) {
            \file_put_contents($this->uploadPath.'/slow'.$i, 'x');
            $outbox->enqueue($connection, Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/slow'.$i);
        }
        $connection->commit();

        // The first claim runs past the budget. It must finish or enter backoff without leasing another row.
        $this->storage->removeDelayUs = 120_000;
        $this->storage->failRemove = $failures;
        $now = \time();
        self::assertSame(1 - $failures, $outbox->drainAll($connection, $now, maxSeconds: 0.1));
        self::assertSame(1, $this->storage->removes);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox WHERE locked_until <> 0'));
        self::assertSame(2 + $failures, $this->rows());

        $this->storage->removeDelayUs = 0;
        self::assertSame(2, $outbox->drainAll($connection, $now));
        self::assertSame($failures, $outbox->drainAll($connection, $now + 60));
        self::assertSame(0, $this->rows());
        self::assertCount(3, $this->invalidated);
    }

    public function testDrainAllStopsAtItsRowBudget(): void
    {
        $outbox = $this->outbox();
        $this->conn()->beginTransaction();
        for ($i = 0; $i < 150; ++$i) {
            \file_put_contents($this->uploadPath.'/f'.$i, 'x');
            $outbox->enqueue($this->conn(), Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/f'.$i);
        }
        $this->conn()->commit();

        self::assertSame(120, $outbox->drainAll($this->conn(), null, 120));
        self::assertSame(30, $this->rows());
        self::assertSame(30, $outbox->drainAll($this->conn()));
    }

    public function testWorkerOnlyModeLeavesTheCleanupToTheCommand(): void
    {
        $this->bootWorkerOnly();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush(); // the row is committed; nothing is drained

        // no listener of this process may start a drain
        foreach (['kernel.terminate', 'console.terminate'] as $name) {
            foreach ($dispatcher->getListeners($name) as $listener) {
                self::assertNotInstanceOf(OutboxDrainSubscriber::class, \is_array($listener) ? $listener[0] : null);
            }
        }
        $this->outbox()->drainWritten();

        self::assertSame(1, $this->rows());
        self::assertFileExists($this->uploadPath.$path);
        self::assertSame(0, $this->storage->removes);
        self::assertSame([], $this->invalidated);

        $this->bootWorkerOnly(); // the worker process
        self::assertStringContainsString('Processed 1', $this->runWorker());

        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(0, $this->rows());
        self::assertCount(1, $this->invalidated, 'the durable invalidation is delivered by the worker');
        self::assertSame($path, $this->invalidated[0]->relativePath);
    }

    public function testWorkerOnlyOuterTransactionRollbackLeavesNoRowAndNoCleanup(): void
    {
        $this->bootWorkerOnly();
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();

        $this->em->beginTransaction();
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();
        self::assertSame(1, $this->rows());
        $this->em->rollback();

        self::assertSame(0, $this->rows());
        self::assertStringContainsString('Processed 0', $this->runWorker());
        self::assertFileExists($this->uploadPath.$path);
        self::assertSame([], $this->invalidated);
    }

    public function testWorkerOnlyOuterTransactionCommitIsCleanedOnlyByTheCommand(): void
    {
        $this->bootWorkerOnly();
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();

        $this->em->beginTransaction();
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();
        $this->em->commit();
        $this->outbox()->drainWritten();

        self::assertSame(1, $this->rows());
        self::assertFileExists($this->uploadPath.$path);
        self::assertStringContainsString('Processed 1', $this->runWorker());
        self::assertFileDoesNotExist($this->uploadPath.$path);
    }

    public function testWorkerOnlyArchiveAndDeleteAreDoneByTheCommandWithoutRemoveEvents(): void
    {
        $this->bootWorkerOnly();
        $events = 0;
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(PreRemoveEvent::class, static function () use (&$events): void {
            ++$events;
        });
        $dispatcher->addListener(PostRemoveEvent::class, static function () use (&$events): void {
            ++$events;
        });
        $e = $this->persistWithFile(UploadableArchiveEntity::class, 'payload', 'doc.pdf');
        $path = $e->getFilePath();
        $this->em->remove($e);
        $this->em->flush();

        self::assertFileExists($this->uploadPath.$path);
        self::assertSame([], $this->archived());
        $this->runWorker();

        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(['payload'], $this->archived());
        self::assertCount(1, $this->invalidated);
        self::assertSame(0, $events, 'Pre/PostRemoveEvent need the original entity: not dispatched by the worker');
    }

    public function testInlineModeStillDispatchesRemoveEventsAndCleansAtFlush(): void
    {
        $events = 0;
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $listeners = \array_map(static fn (mixed $l): mixed => \is_array($l) ? $l[0] : null, $dispatcher->getListeners('kernel.terminate'));
        self::assertNotEmpty(\array_filter($listeners, static fn (mixed $l): bool => $l instanceof OutboxDrainSubscriber));
        $dispatcher->addListener(PreRemoveEvent::class, static function () use (&$events): void {
            ++$events;
        });
        $dispatcher->addListener(PostRemoveEvent::class, static function () use (&$events): void {
            ++$events;
        });
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();
        $this->em->remove($e);
        $this->em->flush();

        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(0, $this->rows());
        self::assertSame(2, $events);
        self::assertCount(1, $this->invalidated);
    }

    public function testWorkerOnlyFailedCleanupIsRetriedByTheCommand(): void
    {
        $this->bootWorkerOnly();
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $path = $e->getFilePath();
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();

        $this->storage->failRemove = 1;
        self::assertStringContainsString('Processed 0', $this->runWorker());
        self::assertSame(1, $this->rows());
        self::assertSame(1, (int) $this->conn()->fetchOne('SELECT attempts FROM chamber_file_outbox'));
        self::assertFileExists($this->uploadPath.$path);

        self::assertSame(1, $this->outbox()->drainAll($this->conn(), \time() + 86400)); // backoff over
        self::assertFileDoesNotExist($this->uploadPath.$path);
        self::assertSame(0, $this->rows());
        self::assertCount(1, $this->invalidated);
    }

    public function testWorkerOnlyOutboxKeepsNoEntityReference(): void
    {
        $this->bootWorkerOnly();
        $e = $this->persistWithFile(UploadableOriginEntity::class, 'x', 'a.txt');
        $this->attach($e, 'y', 'b.txt');
        $this->em->flush();
        $ref = \WeakReference::create($e);
        unset($e);
        $this->em->clear();
        \gc_collect_cycles();

        self::assertNull($ref->get(), 'the outbox of a worker-only process keeps no entity');
        $outbox = new \ReflectionObject($this->outbox());
        foreach (['entities', 'written', 'ids'] as $property) {
            self::assertSame([], $outbox->getProperty($property)->getValue($this->outbox()), $property);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (\scandir($dir) as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            \is_dir($dir.'/'.$item) ? $this->removeDirectory($dir.'/'.$item) : \unlink($dir.'/'.$item);
        }
        \rmdir($dir);
    }
}
