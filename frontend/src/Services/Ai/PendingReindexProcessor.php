<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Terlicko\Web\Exceptions\AiSourceUnavailable;
use Terlicko\Web\Value\Ai\AiContentItem;

/**
 * Re-indexes what the Strapi webhook queued (AiReindexQueue), within minutes of publishing.
 *
 * Targeted per content TYPE, not per entry: a single entry cannot be mapped to its document
 * URL on its own (calendar URLs are de-duplicated over the whole list, section URLs come from
 * the menu, a slug edit changes the URL). So for every changed type:
 *   1. that type is re-extracted from Strapi (one listing; sections one request each),
 *   2. every item goes through ingestContentItem() - unchanged ones are skipped by their
 *      content hash, so only the changed entry is re-embedded,
 *   3. documents of that type no longer extracted (unpublished, hidden, expired, deleted,
 *      renamed) are deleted (guarded, see PrunePlan::createScoped()),
 *   4. files attached to a changed entry, or not indexed yet, are ingested with the same
 *      parent/title logic as the nightly run (PDF text extraction stays in its isolated
 *      child process, see PdfParser::extractTextIsolated()).
 * Media events re-check just that file: deleted from the media library -> removed from the index.
 * Files left behind by an unpublished entry stay until the nightly ai:ingest (which also
 * indexes loose media-library files, so it would keep them anyway).
 *
 * @phpstan-import-type ReindexRequest from AiReindexQueue
 * @phpstan-type ReindexReport array{stats: array<string, int>, messages: list<string>, failed: bool}
 */
readonly final class PendingReindexProcessor
{
    public function __construct(
        private AiContentExtractor $contentExtractor,
        private FileExtractor $fileExtractor,
        private IngestionService $ingestionService,
    ) {}

    /**
     * @param list<ReindexRequest> $requests
     * @return ReindexReport
     */
    public function process(array $requests): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'inaccessible' => 0, 'no_text' => 0, 'skipped' => 0, 'failed' => 0, 'removed' => 0, 'chunks' => 0];
        $messages = [];

        $types = [];
        /** @var array<string, true> $filesToCheck */
        $filesToCheck = [];
        foreach ($requests as $request) {
            if ($request['source'] === AiReindexQueue::SOURCE_MEDIA) {
                if ($request['reference'] !== null) {
                    $filesToCheck[$request['reference']] = true;
                }
                continue;
            }
            $types[$request['source']] = true;
        }

        foreach (array_keys($types) as $type) {
            try {
                $items = iterator_to_array($this->contentExtractor->extractType($type), false);
            } catch (AiSourceUnavailable $e) {
                $messages[] = sprintf('Skipped "%s": %s', $type, $e->getMessage());
                continue;
            } catch (\InvalidArgumentException $e) {
                $messages[] = $e->getMessage();
                continue;
            }

            /** @var array<string, true> $seenUrls */
            $seenUrls = [];
            foreach ($items as $item) {
                /** @var AiContentItem $item */
                $seenUrls[$item->url()] = true;

                try {
                    $result = $this->ingestionService->ingestContentItem($item);
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $messages[] = sprintf('Failed to ingest "%s": %s', $item->title, $e->getMessage());
                    continue;
                }

                $stats[$result['status']]++;
                $stats['chunks'] += $result['chunks_created'];
                $changed = in_array($result['status'], ['created', 'updated'], true);

                foreach ($item->attachments as $attachment) {
                    // Only what the index can hold (docx, video... would be re-checked on every change)
                    if (!self::isIndexableFile($attachment->url)) {
                        continue;
                    }
                    if ($changed || !$this->ingestionService->isIndexed($attachment->url)) {
                        $filesToCheck[$attachment->url] = true;
                    }
                }
            }

            $plan = $this->ingestionService->pruneContentType($type, $seenUrls);
            if ($plan->blocked) {
                $messages[] = sprintf('NOT pruned "%s" (%s), left for the nightly ai:ingest: %s', $type, $plan->blockReason, implode(', ', $plan->toDelete));
            } else {
                $stats['removed'] += count($plan->toDelete);
                foreach ($plan->toDelete as $url) {
                    $messages[] = 'Removed ' . $url;
                }
            }
        }

        if ($filesToCheck !== []) {
            $this->processFiles(array_keys($filesToCheck), $stats, $messages);
        }

        return ['stats' => $stats, 'messages' => $messages, 'failed' => $stats['failed'] > 0];
    }

    /**
     * PDFs and images, the file types FileExtractor lists for the index.
     */
    public static function isIndexableFile(string $url): bool
    {
        return preg_match('/\.(pdf|jpe?g|png|gif|webp)$/i', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /**
     * @param list<string> $urls public file URLs
     * @param array<string, int> $stats
     * @param list<string> $messages
     */
    private function processFiles(array $urls, array &$stats, array &$messages): void
    {
        // Same parents and visibility as the nightly run, so titles/metadata (part of the
        // content hash) do not flip between the two and trigger re-embedding or paid re-OCR
        $contentItems = iterator_to_array($this->contentExtractor->extractAll(), false);
        try {
            $contentItems = array_merge($contentItems, $this->contentExtractor->extractTerkaFaq());
        } catch (AiSourceUnavailable) {
        }
        $fileParents = $this->contentExtractor->buildFileParents($contentItems);
        $hiddenFiles = $this->contentExtractor->extractHiddenAttachmentUrls();

        $library = [];
        foreach ($this->fileExtractor->extractAllPdfFiles() as $file) {
            $library[AiContentExtractor::publicUrl($file['url'])] = ['type' => 'pdf', 'file' => $file];
        }
        foreach ($this->fileExtractor->extractAllImageFiles() as $file) {
            $library[AiContentExtractor::publicUrl($file['url'])] = ['type' => 'image', 'file' => $file];
        }

        foreach ($urls as $url) {
            $entry = $library[$url] ?? null;

            // Deleted from the media library, or only attached to hidden/expired notices
            if ($entry === null || (isset($hiddenFiles[$url]) && !isset($fileParents[$url]))) {
                if ($this->ingestionService->deleteBySourceUrl($url)) {
                    $stats['removed']++;
                    $messages[] = 'Removed ' . $url;
                }
                continue;
            }

            $file = $entry['file'];
            $description = $this->contentExtractor->describeFile($entry['type'], $url, $file['name'], $file['caption'], $file['created_at'], $fileParents);

            try {
                $result = $entry['type'] === 'pdf'
                    ? $this->ingestionService->ingestPdfDocument($url, $description['title'], $description['metadata'])
                    : $this->ingestionService->ingestImageDocument($url, $description['title'], $description['metadata']);
                $stats[$result['status']]++;
                $stats['chunks'] += $result['chunks_created'];
            } catch (\Throwable $e) {
                $stats['failed']++;
                $messages[] = sprintf('Failed to ingest %s %s: %s', $entry['type'], $url, $e->getMessage());

                if ($entry['type'] === 'image') {
                    try {
                        $this->ingestionService->recordFailedImage($url, $description['title'], $description['metadata'], $e->getMessage());
                    } catch (\Throwable) {
                    }
                }
            }
        }
    }
}
