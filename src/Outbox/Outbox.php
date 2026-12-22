<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Outbox;

use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;
use ChamberOrchestra\FileBundle\Handler\Handler;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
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
    /** the identity lookup failed at enqueue: the object cannot be told from a replacement later, so it is never touched */
    public const string VERSION_UNKNOWN = '?';

    private const string CLAIM = 'UPDATE '.self::TABLE.' SET locked_until = ? WHERE id = ? AND locked_until <= ? AND available_at <= ?';
    private const string ROW_COLUMNS = 'id, operation, storage, path, uri, version, archived, removed, invalidated, attempts';
    private const int LEASE_SECONDS = 300;
    private const int MAX_BACKOFF_SECONDS = 3600;
    private const int REQUEST_MAX_ROWS = 1000;
    private const float REQUEST_MAX_SECONDS = 5.0;

    /** @var array<string, object> */
    private array $entities = [];
    /** @var array<int, Connection> */
    private array $written = [];
    /** @var array<int, list<string>> row ids per connection, so entities of rolled-back rows are released */
    private array $ids = [];

    public function __construct(
        private readonly Handler $handler,
        private readonly ?LoggerInterface $logger = null,
        /** elapsed-time budget of one request-path drain; a seam for tests, the default is the production value */
        private readonly float $requestMaxSeconds = self::REQUEST_MAX_SECONDS,
        // opt-in: rows are only written; nothing is drained or remembered in this process, the command does the cleanup
        private readonly bool $workerOnly = false,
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
        // resolved URI at enqueue time: the invalidation of derived data needs no entity and no live configuration
        $table->addColumn('uri', Types::TEXT, ['notnull' => false]);
        // identity of the stored object recorded at enqueue ('' = nothing was stored, null = the storage reports
        // none, VERSION_UNKNOWN = the lookup failed): the copy and the removal are conditional on it, so an object
        // that took over the name is never touched
        $table->addColumn('version', Types::STRING, ['length' => 255, 'notnull' => false]);
        // stages of a row, each one set once and never repeated:
        // archived = the file was copied to the archive of this operation (archive rows only);
        // removed = the file left the storage: a retry (e.g. after a failing listener) must not remove the path
        //   again, it may belong to a newer file by now;
        // invalidated = the derived data was dropped (FileInvalidationEvent). The row is deleted only after that.
        $table->addColumn('archived', Types::INTEGER, ['default' => 0]);
        $table->addColumn('removed', Types::INTEGER, ['default' => 0]);
        $table->addColumn('invalidated', Types::INTEGER, ['default' => 0]);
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

        try {
            $uri = $this->handler->resolveUri($storage, $path);
        } catch (\Throwable) {
            $uri = null; // resolved again when the row is processed; a failure then is retried
        }

        try {
            // identity of the object the flush replaces/removes, taken inside the transaction: an object that takes
            // the name before the first attempt is not ours to touch
            $version = $this->handler->version($storage, $path);
        } catch (\Throwable $e) {
            // not a "missing object" and not "unsupported": the original generation is unidentified. Taking the
            // identity later would take over a replacement, so the row never touches the file.
            $this->logger?->warning('File identity lookup failed, the file is left in the storage.', ['storage' => $storage, 'path' => $path, 'exception' => $e]);
            $version = self::VERSION_UNKNOWN;
        }

        $connection->insert(self::TABLE, [
            'id' => $id,
            'operation' => $operation,
            'storage' => $storage,
            'entity_class' => $entityClass,
            'path' => $path,
            'uri' => $uri,
            'version' => $version,
            'archived' => 0,
            'removed' => 0,
            'invalidated' => 0,
            'attempts' => 0,
            'available_at' => 0,
            'locked_until' => 0,
            'created_at' => \time(),
        ]);

        if ($this->workerOnly) {
            return; // keeps nothing: a long-lived process never accumulates entities, ids or connections
        }

        $this->entities[$id] = $entity;
        $this->written[$key = \spl_object_id($connection)] = $connection;
        $this->ids[$key][] = $id;
    }

    /**
     * Processes the rows written by this process once their connection is outside a transaction: batch after batch
     * within a budget. An in-flight operation finishes even when the budget expires.
     */
    public function drainWritten(): void
    {
        if ($this->workerOnly) {
            return;
        }

        foreach ($this->written as $key => $connection) {
            if ($connection->getTransactionNestingLevel() > 0) {
                continue;
            }

            unset($this->written[$key]);

            try {
                $this->drainAll($connection, null, self::REQUEST_MAX_ROWS, $this->requestMaxSeconds);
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
     * Processes one batch of due rows and returns the number of operations completed. Does nothing inside a
     * transaction: only committed rows may be acted upon.
     */
    public function drain(Connection $connection, ?int $now = null, int $limit = 100): int
    {
        return $this->batch($connection, $now, $limit)[1];
    }

    /**
     * Processes batch after batch until no due row is left (rows that failed are not due until their backoff
     * ends) and returns the number of operations completed. Optionally stops after $maxRows attempted rows or
     * $maxSeconds (checked before each claim). A non-positive budget starts no work.
     */
    public function drainAll(Connection $connection, ?int $now = null, ?int $maxRows = null, ?float $maxSeconds = null): int
    {
        $deadlineNs = null === $maxSeconds ? null : \hrtime(true) + $maxSeconds * 1e9;
        $left = $maxRows ?? \PHP_INT_MAX;
        $total = 0;
        while ($left > 0 && (null === $deadlineNs || \hrtime(true) < $deadlineNs)) {
            [$attempted, $done] = $this->batch($connection, $now, \min(100, $left), $deadlineNs);
            if (0 === $attempted) {
                break;
            }

            $total += $done;
            $left -= $attempted;
        }

        return $total;
    }

    /**
     * @return array{int, int} rows attempted, rows completed
     */
    private function batch(Connection $connection, ?int $now, int $limit, ?float $deadlineNs = null): array
    {
        if ($connection->getTransactionNestingLevel() > 0) {
            return [0, 0];
        }

        // A PostgreSQL claim returns a result set, so DBAL cannot infer that it is a write.
        if ($connection instanceof PrimaryReadReplicaConnection) {
            $connection->ensureConnectedToPrimary();
        }

        $now ??= \time();
        $rows = $connection->fetchFirstColumn(
            'SELECT id FROM '.self::TABLE.' WHERE available_at <= ? AND locked_until <= ? ORDER BY created_at, id LIMIT '.$limit,
            [$now, $now],
        );

        $returning = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $attempted = $done = 0;
        foreach ($rows as $id) {
            // Check before taking the lease. A claimed row must be completed or rescheduled.
            if (null !== $deadlineNs && \hrtime(true) >= $deadlineNs) {
                break;
            }

            // Recheck eligibility atomically. The initial IDs may already have been processed
            // or put into backoff. Only the state at or after the claim is authoritative.
            $params = [$now + self::LEASE_SECONDS, $id, $now, $now];
            if (!$returning && 1 !== $connection->executeStatement(self::CLAIM, $params)) {
                continue;
            }

            /** @var array{id: string, operation: string, storage: string, path: string, uri: string|null, version: string|null, archived: int|string, removed: int|string, invalidated: int|string, attempts: int|string}|false $row */
            $row = $returning
                ? $connection->fetchAssociative(self::CLAIM.' RETURNING '.self::ROW_COLUMNS, $params)
                : $connection->fetchAssociative('SELECT '.self::ROW_COLUMNS.' FROM '.self::TABLE.' WHERE id = ?', [$id]);
            if (false === $row) {
                continue;
            }

            ++$attempted;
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

        return [$attempted, $done];
    }

    public function reset(): void
    {
        $this->ids = [];
        $this->entities = [];
        $this->written = [];
    }

    /**
     * Runs the stages of a row in order; each finished stage is recorded in the row before the next one starts,
     * so a retry (even in another process, even without the entity) continues where the previous attempt stopped.
     * A crash between a stage and its record repeats that stage: every stage is idempotent.
     *
     * @param array{id: string, operation: string, storage: string, path: string, uri: string|null, version: string|null, archived: int|string, removed: int|string, invalidated: int|string} $row
     */
    private function process(array $row, Connection $connection): void
    {
        $id = $row['id'];
        $mark = static function (string $stage, int|string $value = 1) use ($connection, $id): void {
            $connection->update(self::TABLE, [$stage => $value], ['id' => $id]);
        };

        // null: the storage has no identity, the removal is unconditional (only the stages protect it)
        $expected = $this->handler->isVersioned($row['storage']) ? ($row['version'] ?? self::VERSION_UNKNOWN) : null;
        $touchable = null === $expected || ('' !== $expected && self::VERSION_UNKNOWN !== $expected);

        if (1 !== (int) $row['removed']) {
            $markedRemoved = false;
            if (!$touchable) {
                // '' = nothing was stored; otherwise the original is unidentified: leaving it is the safe error
                if ('' !== $expected) {
                    $this->logger?->warning('File left in the storage: its identity was not recorded.', ['storage' => $row['storage'], 'path' => $row['path']]);
                }
            } else {
                try {
                    if (self::ARCHIVE === $row['operation'] && 1 !== (int) $row['archived']) {
                        // throws (the source stays, the row is retried) when the copy fails
                        $this->handler->copyToArchive($row['storage'], $row['path'], $id, $expected);
                        $mark('archived');
                    }

                    // pre/post remove events are dispatched only while the originating entity is still in memory
                    if (self::REMOVE === $row['operation'] && null !== ($entity = $this->entities[$id] ?? null)) {
                        $this->handler->remove($entity, $row['storage'], $row['path'], static function () use ($mark, &$markedRemoved): void {
                            $mark('removed');
                            $markedRemoved = true;
                        }, $expected);
                    } else {
                        $this->handler->discard($row['storage'], $row['path'], $expected);
                    }
                } catch (OwnershipLostException $e) {
                    $this->logger?->warning('File left in the storage: another object took over its name.', ['storage' => $row['storage'], 'path' => $row['path'], 'exception' => $e]);
                }
            }
            if (!$markedRemoved) {
                $mark('removed');
            }
        }

        if (1 !== (int) $row['invalidated']) {
            $this->handler->invalidate($id, $row['storage'], $row['path'], $row['uri'], null === $expected || !$touchable ? null : $expected);
            $mark('invalidated');
        }
    }
}
