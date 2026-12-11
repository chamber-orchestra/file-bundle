<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Outbox;

use ChamberOrchestra\FileBundle\Handler\Handler;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Transactional outbox for file cleanup (removal / archiving of replaced or deleted files).
 *
 * Rows are written with the DBAL connection of the flushing EntityManager inside the flush
 * transaction (an outer transaction included), so a rolled-back transaction leaves no row and the
 * file stays untouched. Rows are processed only outside any transaction: right after a flush that
 * committed, at kernel/console terminate, or by the chamber:file:outbox:process command. Processing
 * is idempotent and failures are logged and retried with exponential backoff.
 */
final class Outbox implements ResetInterface
{
    public const string TABLE = 'chamber_file_outbox';
    public const string REMOVE = 'remove';
    public const string ARCHIVE = 'archive';

    private const int LEASE_SECONDS = 300;
    private const int MAX_BACKOFF_SECONDS = 3600;

    /** @var array<string, object> */
    private array $entities = [];
    /** @var array<int, Connection> */
    private array $written = [];
    /** @var array<int, list<string>> row ids per connection, so entities of rolled-back rows are released */
    private array $ids = [];

    public function __construct(
        private readonly Handler $handler,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function configureSchema(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $table = $schema->createTable(self::TABLE);
        $table->addColumn('id', Types::STRING, ['length' => 32]);
        $table->addColumn('operation', Types::STRING, ['length' => 16]);
        $table->addColumn('storage', Types::STRING, ['length' => 255]);
        $table->addColumn('entity_class', Types::STRING, ['length' => 255]);
        $table->addColumn('path', Types::TEXT);
        // 1 once the file left the storage: a retry (e.g. after a failing PostRemove listener) must not
        // remove the path again, it may belong to a newer file by now
        $table->addColumn('removed', Types::INTEGER, ['default' => 0]);
        $table->addColumn('attempts', Types::INTEGER, ['default' => 0]);
        $table->addColumn('available_at', Types::BIGINT, ['default' => 0]);
        $table->addColumn('locked_until', Types::BIGINT, ['default' => 0]);
        $table->addColumn('created_at', Types::BIGINT);
        $table->addColumn('last_error', Types::TEXT, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['available_at'], 'idx_chamber_file_outbox_available');
    }

    /**
     * Must be called while the transaction that changes the owning entity is open.
     */
    public function enqueue(Connection $connection, string $operation, string $storage, object $entity, string $entityClass, string $path): void
    {
        $id = \bin2hex(\random_bytes(16));

        $connection->insert(self::TABLE, [
            'id' => $id,
            'operation' => $operation,
            'storage' => $storage,
            'entity_class' => $entityClass,
            'path' => $path,
            'removed' => 0,
            'attempts' => 0,
            'available_at' => 0,
            'locked_until' => 0,
            'created_at' => \time(),
        ]);

        $this->entities[$id] = $entity;
        $this->written[$key = \spl_object_id($connection)] = $connection;
        $this->ids[$key][] = $id;
    }

    /**
     * Processes the rows written by this process once their connection is outside a transaction.
     */
    public function drainWritten(): void
    {
        foreach ($this->written as $key => $connection) {
            if ($connection->getTransactionNestingLevel() > 0) {
                continue;
            }

            unset($this->written[$key]);

            try {
                $this->drain($connection);
            } catch (\Throwable $e) {
                // the transaction has committed: the rows stay for the next drain or the command
                $this->logger?->error('File outbox could not be processed.', ['exception' => $e]);
            } finally {
                // rows of a rolled-back transaction never get drained: release their entities here
                foreach ($this->ids[$key] ?? [] as $id) {
                    unset($this->entities[$id]);
                }
                unset($this->ids[$key]);
            }
        }
    }

    /**
     * Processes due rows and returns the number of operations completed. Does nothing inside a
     * transaction: only committed rows may be acted upon.
     */
    public function drain(Connection $connection, ?int $now = null, int $limit = 100): int
    {
        if ($connection->getTransactionNestingLevel() > 0) {
            return 0;
        }

        $now ??= \time();
        /** @var list<array{id: string, operation: string, storage: string, path: string, removed: int|string, attempts: int|string}> $rows */
        $rows = $connection->fetchAllAssociative(
            'SELECT id, operation, storage, path, removed, attempts FROM '.self::TABLE.' WHERE available_at <= ? AND locked_until <= ? ORDER BY created_at, id LIMIT '.$limit,
            [$now, $now],
        );

        $done = 0;
        foreach ($rows as $row) {
            // atomic claim: a concurrent drainer gets 0 affected rows and skips the row
            $claimed = $connection->executeStatement(
                'UPDATE '.self::TABLE.' SET locked_until = ? WHERE id = ? AND locked_until <= ?',
                [$now + self::LEASE_SECONDS, $row['id'], $now],
            );
            if (1 !== $claimed) {
                continue;
            }

            try {
                $this->process($row, $connection);
                $connection->delete(self::TABLE, ['id' => $row['id']]);
                ++$done;
            } catch (\Throwable $e) {
                $attempts = (int) $row['attempts'] + 1;
                $this->logger?->error('File cleanup failed, will be retried.', [
                    'operation' => $row['operation'],
                    'storage' => $row['storage'],
                    'path' => $row['path'],
                    'attempts' => $attempts,
                    'exception' => $e,
                ]);
                $connection->executeStatement(
                    'UPDATE '.self::TABLE.' SET attempts = ?, available_at = ?, locked_until = 0, last_error = ? WHERE id = ?',
                    [$attempts, $now + \min(self::MAX_BACKOFF_SECONDS, 30 * (2 ** \min($attempts, 7))), \mb_substr($e::class.': '.$e->getMessage(), 0, 2000), $row['id']],
                );
            } finally {
                unset($this->entities[$row['id']]);
            }
        }

        return $done;
    }

    public function reset(): void
    {
        $this->ids = [];
        $this->entities = [];
        $this->written = [];
    }

    /**
     * @param array{id: string, operation: string, storage: string, path: string, removed: int|string} $row
     */
    private function process(array $row, Connection $connection): void
    {
        if (self::ARCHIVE === $row['operation']) {
            $this->handler->archive($row['storage'], $row['path']);

            return;
        }

        if (1 === (int) $row['removed']) {
            return;
        }

        // pre/post remove events are dispatched only while the originating entity is still in memory
        if (null !== ($entity = $this->entities[$row['id']] ?? null)) {
            $this->handler->remove(
                $entity,
                $row['storage'],
                $row['path'],
                static function () use ($connection, $row): void {
                    $connection->update(self::TABLE, ['removed' => 1], ['id' => $row['id']]);
                },
            );

            return;
        }

        $this->handler->discard($row['storage'], $row['path']);
    }
}
