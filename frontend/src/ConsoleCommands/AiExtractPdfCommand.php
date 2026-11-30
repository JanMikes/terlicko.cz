<?php

declare(strict_types=1);

namespace Terlicko\Web\ConsoleCommands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Terlicko\Web\Services\Ai\PdfParser;

/**
 * Internal: prints the raw text of one PDF to stdout. Run by PdfParser::extractTextIsolated()
 * as a child process so a memory-hungry PDF cannot take the whole ingest down.
 */
#[AsCommand(name: 'ai:extract-pdf', description: 'Print the text of one PDF (internal, used by ai:ingest)', hidden: true)]
final class AiExtractPdfCommand extends Command
{
    public function __construct(
        private readonly PdfParser $pdfParser,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('url', InputArgument::REQUIRED, 'PDF path or URL');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $url = $input->getArgument('url');
        \assert(\is_string($url));

        $output->write($this->pdfParser->extractText($url)['text'], options: OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
