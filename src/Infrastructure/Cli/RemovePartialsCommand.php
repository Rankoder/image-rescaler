<?php

declare(strict_types=1);

namespace App\Infrastructure\Cli;

use App\Domain\Interfaces\StorageCleanup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Removes the partial files a killed process left in the storage and input directories; the containers run it
 * on start. It says nothing when it succeeds and does not touch any other file.
 */
#[AsCommand(name: 'app:storage:remove-partials', description: 'Removes partial files left by a killed process')]
final class RemovePartialsCommand extends Command
{
    public function __construct(
        private readonly StorageCleanup $cleanup,
        private readonly FailureReport $failure,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->cleanup->removePartials();
        } catch (Throwable $failure) {
            return $this->failure->write($output, 'The partial files could not be removed.', 'Removing partial files failed', $failure);
        }

        return Command::SUCCESS;
    }
}
