<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Events;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * A file left its storage (removed or archived): everything derived from it (image variants, CDN or cache entries)
 * must be dropped. It is carried by the durable outbox row and needs no ORM entity, so it is delivered after a
 * retry, from another process or from the command as well. A row is complete only after every listener returned,
 * and a delivery may be repeated: listeners must be idempotent.
 */
final class FileInvalidationEvent extends Event
{
    public function __construct(
        /** identity of the outbox operation, stable across redeliveries */
        public readonly string $operationId,
        public readonly string $storage,
        public readonly string $relativePath,
        public readonly string $resolvedPath,
        public readonly ?string $resolvedUri,
        /** storage identity of the removed object, when the storage reports one */
        public readonly ?string $version = null,
    ) {
    }
}
