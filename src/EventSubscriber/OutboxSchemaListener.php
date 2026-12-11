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
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Adds the outbox table to the schema, so doctrine:schema:update and migrations:diff pick it up.
 */
#[AsDoctrineListener(ToolEvents::postGenerateSchema)]
final class OutboxSchemaListener
{
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        Outbox::configureSchema($args->getSchema());
    }
}
