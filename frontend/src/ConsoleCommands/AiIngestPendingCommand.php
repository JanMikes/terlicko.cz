<?php

declare(strict_types=1);

namespace Terlicko\Web\ConsoleCommands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Terlicko\Web\Services\Ai\AiIngestLock;
use Terlicko\Web\Services\Ai\AiReindexQueue;
use Terlicko\Web\Services\Ai\PendingReindexProcessor;

/**
 * Cron, every 5 minutes: re-index content the Strapi webhook marked as changed.
 * Without queued changes it exits immediately (no Strapi or OpenAI calls).
 * The nightly ai:ingest stays the full safety net.
 */
#[AsCommand(
    name: 'ai:ingest-pending',
    description: 'Re-index AI content changed in Strapi since the last run (queued by the Strapi webhook)'
)]
final class AiIngestPendingCommand extends Command
{
    public function __construct(
        private readonly AiReindexQueue $queue,
        private readonly PendingReindexProcessor $processor,
        private readonly AiIngestLock $lock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $requests = $this->queue->pending();
        if ($requests === []) {
            $io->comment('Nothing queued.');

            return Command::SUCCESS;
        }

        // Another ingest (nightly, or a previous slow run) is writing: the queue waits for the next run
        if (!$this->lock->tryAcquire()) {
            $io->comment(sprintf('%d queued change(s) wait: another AI ingest is running.', count($requests)));

            return Command::SUCCESS;
        }

        try {
            $lastId = max(array_column($requests, 'id'));
            $io->comment(sprintf('Re-indexing %d queued change(s): %s', count($requests), implode(', ', array_unique(array_column($requests, 'source')))));

            try {
                $report = $this->processor->process($requests);
            } catch (\Throwable $e) {
                $dropped = $this->queue->fail($lastId);
                $io->error(sprintf('Re-index failed (%s), will retry%s.', $e->getMessage(), $dropped > 0 ? sprintf('; %d request(s) dropped after %d attempts', $dropped, AiReindexQueue::MAX_ATTEMPTS) : ''));

                return Command::FAILURE;
            }

            foreach ($report['messages'] as $message) {
                $io->writeln(' - ' . $message);
            }
            $io->writeln(implode(', ', array_map(
                static fn (string $key, int $count): string => $key . ': ' . $count,
                array_keys($report['stats']),
                array_values($report['stats']),
            )));

            if ($report['failed']) {
                $dropped = $this->queue->fail($lastId);
                $io->warning(sprintf('Some items failed, they are retried in the next run%s.', $dropped > 0 ? sprintf(' (%d request(s) dropped after %d attempts)', $dropped, AiReindexQueue::MAX_ATTEMPTS) : ''));

                return Command::SUCCESS;
            }

            $this->queue->complete($lastId);
            $io->success('Re-index done.');

            return Command::SUCCESS;
        } finally {
            $this->lock->release();
        }
    }
}
