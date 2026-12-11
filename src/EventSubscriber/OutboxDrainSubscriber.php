<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\EventSubscriber;

use ChamberOrchestra\FileBundle\Outbox\Outbox;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Best-effort drain for rows written inside a transaction that was committed after the flush
 * (e.g. a request-wide transaction). Correctness does not depend on it: the rows are durable and
 * the command or the next flush processes them. It costs nothing when this process wrote no row.
 */
final class OutboxDrainSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Outbox $outbox)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'kernel.terminate' => 'drain',
            'console.terminate' => 'drain',
        ];
    }

    public function drain(): void
    {
        $this->outbox->drainWritten();
    }
}
