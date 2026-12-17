<?php

declare(strict_types=1);

namespace App\Infrastructure\Cli;

use App\Domain\Interfaces\StorageCleanup;
use App\Domain\ValueObjects\CleanupResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Throwable;

/**
 * Brings the local storage and input directories back to their initial state. It is not there in prod, where it
 * could wipe real data, and it never touches S3 or Dropbox.
 */
#[WhenNot('prod')]
#[AsCommand(name: 'app:storage:clean', description: 'Removes stored and added images and restores the samples (not in prod)')]
final class CleanStorageCommand extends Command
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
            $result = $this->cleanup->clean();
        } catch (Throwable $failure) {
            return $this->failure->write($output, 'The storage could not be cleaned.', 'Cleaning the storage failed', $failure);
        }

        $this->report($output, $result);

        return Command::SUCCESS;
    }

    private function report(OutputInterface $output, CleanupResult $result): void
    {
        $output->writeln(sprintf('Removed %d %s.', $result->removed, $result->removed === 1 ? 'file' : 'files'));
        if ($result->inputSkipped) {
            $output->writeln('The input directory is outside the storage directory and was left as it is.');
        }
    }
}
