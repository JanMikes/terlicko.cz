<?php

declare(strict_types=1);

namespace Terlicko\Web\ConsoleCommands;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Terlicko\Web\Services\Ai\ConversationPurger;
use Terlicko\Web\Value\Ai\ConversationPurgeResult;

/**
 * Retention of AI chat conversations (product owner decision: 24 months). Run nightly from
 * the server cron. Deletes conversations whose last activity is older than --older-than,
 * with their messages and feedback, plus off-topic violations older than the cutoff.
 * Months older than the retention can no longer be covered by the monthly usage report.
 */
#[AsCommand(name: 'ai:purge-conversations', description: 'Delete AI conversations older than the retention period')]
final class AiPurgeConversationsCommand extends Command
{
    /** Safety net against a typo such as --older-than="24 hours": never purge recent data */
    private const string MIN_RETENTION = '30 days';

    public function __construct(
        private readonly ConversationPurger $purger,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Retention period, a relative date such as "24 months"', '24 months')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be deleted')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Conversations deleted per transaction', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = $this->clock->now();

        $olderThan = $input->getOption('older-than');
        $batchSize = $input->getOption('batch-size');
        \assert(\is_string($olderThan));

        $cutoff = self::cutoff($now, $olderThan);
        if ($cutoff === null || $cutoff > $now->modify('-' . self::MIN_RETENTION)) {
            $io->error(sprintf('Invalid --older-than "%s": give a period of at least %s, e.g. "24 months"', $olderThan, self::MIN_RETENTION));

            return Command::INVALID;
        }
        if (!is_numeric($batchSize) || (int) $batchSize < 1) {
            $io->error('--batch-size must be a positive integer');

            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $io->writeln(sprintf('Cutoff: last activity before %s (%s)%s', $cutoff->format('Y-m-d H:i:s T'), $olderThan, $dryRun ? ' - DRY RUN' : ''));

        $result = $dryRun ? $this->purger->count($cutoff) : $this->purger->purge($cutoff, (int) $batchSize);
        $this->printResult($io, $result, $dryRun);

        return Command::SUCCESS;
    }

    private static function cutoff(\DateTimeImmutable $now, string $olderThan): ?\DateTimeImmutable
    {
        $olderThan = trim($olderThan);
        if (preg_match('/^\d+\s*[a-z]+$/i', $olderThan) !== 1) {
            return null;
        }

        try {
            return $now->modify('-' . $olderThan);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }

    private function printResult(SymfonyStyle $io, ConversationPurgeResult $result, bool $dryRun): void
    {
        $io->table(
            ['', $dryRun ? 'Would delete' : 'Deleted'],
            [
                ['Conversations', $result->conversations],
                ['Messages', $result->messages],
                ['Message feedback', $result->feedback],
                ['Off-topic violations', $result->offtopicViolations],
            ],
        );
    }
}
