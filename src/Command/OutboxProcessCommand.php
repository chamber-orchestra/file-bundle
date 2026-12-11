<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Command;

use ChamberOrchestra\FileBundle\Outbox\Outbox;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'chamber:file:outbox:process', description: 'Removes/archives files whose owning transaction has committed (retries failed ones).')]
final class OutboxProcessCommand extends Command
{
    public function __construct(private readonly Outbox $outbox, private readonly ManagerRegistry $registry)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('connection', null, InputOption::VALUE_REQUIRED, 'DBAL connection name (default connection when omitted)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getOption('connection');
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $this->registry->getConnection(\is_string($name) ? $name : null);

        $total = 0;
        while (0 < ($done = $this->outbox->drain($connection))) {
            $total += $done;
        }

        $output->writeln(\sprintf('Processed %d file operation(s).', $total));

        return Command::SUCCESS;
    }
}
