<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Symfony\Component\Config\Loader\LoaderInterface;

/** TestKernel with the opt-in outbox_worker_only mode: the cleanup is done only by chamber:file:outbox:process. */
class WorkerOnlyKernel extends TestKernel
{
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function ($container): void {
            $container->loadFromExtension('chamber_orchestra_file', ['outbox_worker_only' => true]);
        });
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_worker';
    }
}
