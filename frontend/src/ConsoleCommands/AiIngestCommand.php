<?php

declare(strict_types=1);

namespace Terlicko\Web\ConsoleCommands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Terlicko\Web\Exceptions\AiSourceUnavailable;
use Terlicko\Web\Services\Ai\AiContentExtractor;
use Terlicko\Web\Services\Ai\AiIngestLock;
use Terlicko\Web\Services\Ai\FileExtractor;
use Terlicko\Web\Services\Ai\IngestionService;
use Terlicko\Web\Value\Ai\AiContentItem;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;
use Terlicko\Web\Value\Ai\PrunePlan;

/**
 * Incremental: unchanged documents (same content hash) are skipped, so it is safe to run nightly.
 * After a complete run, documents not seen anymore (deleted, hidden, expired) are pruned.
 */
#[AsCommand(
    name: 'ai:ingest',
    description: 'Ingest documents and content for AI RAG chatbot'
)]
final class AiIngestCommand extends Command
{
    public function __construct(
        private readonly IngestionService $ingestionService,
        private readonly AiContentExtractor $contentExtractor,
        private readonly FileExtractor $fileExtractor,
        private readonly AiIngestLock $lock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force ingestion even if documents are unchanged')
            ->addOption('pdf-only', null, InputOption::VALUE_NONE, 'Ingest only PDF documents (no pruning)')
            ->addOption('images-only', null, InputOption::VALUE_NONE, 'Ingest only image documents (OCR) (no pruning)')
            ->addOption('content-only', null, InputOption::VALUE_NONE, 'Ingest only web content (no pruning)')
            ->addOption('no-prune', null, InputOption::VALUE_NONE, 'Do not delete documents that were not seen in this run')
            ->addOption('prune-force', null, InputOption::VALUE_NONE, sprintf('Prune even if more than %d%% of documents would be deleted', (int) (PrunePlan::MAX_RATIO * 100)));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('AI Document Ingestion');

        // ai:ingest-pending runs every few minutes and is short: wait for it, never run in parallel
        if (!$this->lock->acquire(timeoutSeconds: 1800)) {
            $io->error('Another AI ingest is still running (lock held for 30 minutes), giving up.');

            return Command::FAILURE;
        }

        try {
            return $this->ingest($input, $io);
        } finally {
            $this->lock->release();
        }
    }

    private function ingest(InputInterface $input, SymfonyStyle $io): int
    {

        $force = (bool) $input->getOption('force');
        $pdfOnly = (bool) $input->getOption('pdf-only');
        $imagesOnly = (bool) $input->getOption('images-only');
        $contentOnly = (bool) $input->getOption('content-only');
        $isFullRun = !$pdfOnly && !$imagesOnly && !$contentOnly;

        if ($force) {
            $io->warning('Force mode enabled - all documents will be re-ingested');
        }

        // Fatal errors (Strapi unreachable...) abort the run before anything is pruned
        try {
            $contentItems = iterator_to_array($this->contentExtractor->extractAll(), false);

            // Optional source: until its API permission is granted Strapi answers 403 - keep its
            // indexed documents (mark them seen) instead of aborting the whole ingest
            $faqUnavailable = false;
            if (!$pdfOnly && !$imagesOnly) {
                try {
                    $contentItems = array_merge($contentItems, $this->contentExtractor->extractTerkaFaq());
                } catch (AiSourceUnavailable $e) {
                    $faqUnavailable = true;
                    $io->warning('FAQ (Terka – otázky a odpovědi) skipped, its indexed answers are kept: ' . $e->getMessage());
                }
            }
            $fileParents = $this->contentExtractor->buildFileParents($contentItems);
            $hiddenFiles = $this->contentExtractor->extractHiddenAttachmentUrls();
            $pdfFiles = $contentOnly || $imagesOnly ? [] : $this->fileExtractor->extractAllPdfFiles();
            $imageFiles = $contentOnly || $pdfOnly ? [] : $this->fileExtractor->extractAllImageFiles();
        } catch (\Throwable $e) {
            $io->error('Failed to load content from Strapi, nothing was ingested or pruned: ' . $e->getMessage());

            return Command::FAILURE;
        }

        /** @var array<string, true> $seenUrls */
        $seenUrls = $faqUnavailable ? $this->ingestionService->contentSourceUrls(AiDocumentMetadata::TYPE_FAQ) : [];
        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'inaccessible' => 0, 'no_text' => 0, 'skipped' => 0, 'failed' => 0, 'hidden' => 0, 'chunks' => 0];

        foreach (['pdf' => $pdfFiles, 'image' => $imageFiles] as $type => $files) {
            if ($files === []) {
                continue;
            }

            $io->section($type === 'pdf' ? 'Processing PDF Documents' : 'Processing Image Documents (OCR)');
            $io->comment(sprintf('Found %d files', count($files)));
            $progressBar = $io->createProgressBar(count($files));
            $progressBar->start();

            foreach ($files as $file) {
                $progressBar->advance();
                $publicUrl = AiContentExtractor::publicUrl($file['url']);

                // Attached only to hidden/expired notices -> not indexed (and pruned if it was)
                if (isset($hiddenFiles[$publicUrl]) && !isset($fileParents[$publicUrl])) {
                    $stats['hidden']++;
                    continue;
                }

                // Seen regardless of the outcome below: a transient failure must not prune the document
                $seenUrls[$publicUrl] = true;
                $description = $this->contentExtractor->describeFile($type, $publicUrl, $file['name'], $file['caption'], $file['created_at'], $fileParents);

                try {
                    $result = $type === 'pdf'
                        ? $this->ingestionService->ingestPdfDocument($publicUrl, $description['title'], $description['metadata'], $force)
                        : $this->ingestionService->ingestImageDocument($publicUrl, $description['title'], $description['metadata'], $force);
                    $stats[$result['status']]++;
                    $stats['chunks'] += $result['chunks_created'];
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $io->newLine();
                    $io->warning(sprintf('Failed to process %s %s: %s', $type, $file['name'], $e->getMessage()));

                    if ($type === 'image') {
                        // Record the failure (the document counts as known); the next run retries the OCR
                        try {
                            $this->ingestionService->recordFailedImage($publicUrl, $description['title'], $description['metadata'], $e->getMessage());
                        } catch (\Throwable) {
                        }
                    }
                }
            }

            $progressBar->finish();
            $io->newLine(2);
        }

        if (!$pdfOnly && !$imagesOnly) {
            $io->section('Processing Web Content');
            $io->comment(sprintf('Found %d content items (úřední deska, aktuality, kalendář akcí, sekce, FAQ)', count($contentItems)));
            $progressBar = $io->createProgressBar(count($contentItems));
            $progressBar->start();

            foreach ($contentItems as $item) {
                /** @var AiContentItem $item */
                $progressBar->advance();
                $seenUrls[$item->url()] = true;

                try {
                    $result = $this->ingestionService->ingestContentItem($item, $force);
                    $stats[$result['status']]++;
                    $stats['chunks'] += $result['chunks_created'];
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $io->newLine();
                    $io->error(sprintf('Failed to process content %s: %s', $item->title, $e->getMessage()));
                }
            }

            $progressBar->finish();
            $io->newLine(2);
        }

        $io->section('Summary');
        $io->table(['Result', 'Count'], array_map(
            static fn (string $key, int $count): array => [$key, $count],
            array_keys($stats),
            array_values($stats),
        ));

        $pruneOk = true;
        if ($isFullRun && !$input->getOption('no-prune')) {
            $pruneOk = $this->prune($io, $seenUrls, (bool) $input->getOption('prune-force'));
        } else {
            $io->comment('Pruning skipped (partial run or --no-prune).');
        }

        $io->success(sprintf(
            'Created %d, updated %d documents, %d chunks embedded (peak memory %d MB)',
            $stats['created'],
            $stats['updated'],
            $stats['chunks'],
            memory_get_peak_usage(true) >> 20,
        ));

        // Non-zero exit on a blocked prune so the nightly cron alerts instead of warning forever
        return $pruneOk ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param array<string, true> $seenUrls
     * @return bool false when the prune was blocked (needs a human look)
     */
    private function prune(SymfonyStyle $io, array $seenUrls, bool $pruneForce): bool
    {
        $io->section('Pruning documents not seen in this run');
        $plan = $this->ingestionService->prune($seenUrls, $pruneForce);

        if ($plan->toDelete === []) {
            $io->comment('Nothing to prune.');
            return true;
        }

        $io->listing(array_values($plan->toDelete));

        if ($plan->blocked) {
            $io->error(sprintf('NOT pruned: %s. Check the list above, then rerun with --prune-force.', $plan->blockReason));
            return false;
        }

        $io->comment(sprintf('Pruned %d of %d documents.', count($plan->toDelete), $plan->totalDocuments));
        return true;
    }
}
