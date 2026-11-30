<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Terlicko\Web\Entity\AiChunk;
use Terlicko\Web\Entity\AiDocument;
use Terlicko\Web\Entity\AiEmbedding;
use Terlicko\Web\Repository\AiDocumentRepository;
use Terlicko\Web\Value\Ai\AiContentItem;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;
use Terlicko\Web\Value\Ai\PrunePlan;

/**
 * @phpstan-type IngestResult array{status: 'created'|'updated'|'unchanged'|'inaccessible'|'no_text'|'skipped', message: string, chunks_created: int}
 */
readonly final class IngestionService
{
    /**
     * Part of every content hash. Bump it whenever the way documents are turned into
     * chunks/embeddings changes, so the next (incremental) run re-processes everything once.
     *
     * 2: per-chunk "Dokument:" header, metadata JSON, heading-aware chunking, PDF line breaks
     */
    public const string INGESTION_VERSION = '2';

    private const int TITLE_MAX_LENGTH = 500;

    /** Less extracted text than this = scanned PDF (text drawn as images), worth OCR. */
    private const int SCANNED_PDF_MAX_CHARS = 200;

    /** Inline PDF input limit is 32 MB per request; keep well below (base64 adds a third). */
    private const int SCANNED_PDF_MAX_BYTES = 15 * 1024 * 1024;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private AiDocumentRepository $documentRepository,
        private PdfParser $pdfParser,
        private ImageOcrService $imageOcrService,
        private TextChunker $textChunker,
        private EmbeddingService $embeddingService,
        private DocumentHasher $documentHasher,
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @return IngestResult
     */
    public function ingestPdfDocument(string $sourceUrl, string $title, AiDocumentMetadata $metadata, bool $force = false): array
    {
        // Internal URL for downloading PDF content within Docker network
        $downloadUrl = $this->internalUrl($sourceUrl);

        if (!$this->isFileAccessible($downloadUrl)) {
            return $this->result('inaccessible', 'File not accessible');
        }

        $title = $this->truncateTitle($title);
        $fileHash = $this->documentHasher->hashUrl($downloadUrl);
        $contentHash = $this->contentHash($fileHash, $title, $metadata);
        $existingDocument = $this->documentRepository->findBySourceUrl($sourceUrl);

        if (!$force && $existingDocument !== null && $existingDocument->getContentHash() === $contentHash) {
            return $this->result('unchanged', 'Document unchanged');
        }

        $text = $this->pdfParser->cleanText($this->pdfParser->extractTextIsolated($downloadUrl));
        if (mb_strlen(trim($text)) < self::SCANNED_PDF_MAX_CHARS) {
            $text = $this->ocrScannedPdf($downloadUrl, $sourceUrl) ?? $text;
        }
        if (!$this->pdfParser->looksLikeProse($text)) {
            $text = ''; // drawing/map labels: keep the document (with its title) but no noise chunks
        }

        return $this->storeDocument($existingDocument, $sourceUrl, $title, 'pdf', $metadata, $contentHash, $text);
    }

    /**
     * OCR a PDF whose text layer is empty (scans, text exported as images).
     * Returns null when the file is too large to send; API errors propagate so the
     * document is retried on the next run instead of being stored empty.
     */
    private function ocrScannedPdf(string $downloadUrl, string $sourceUrl): ?string
    {
        $bytes = $this->httpClient->request('GET', $downloadUrl)->getContent();
        if (strlen($bytes) > self::SCANNED_PDF_MAX_BYTES) {
            return null;
        }

        return $this->imageOcrService->extractTextFromPdf($bytes, basename((string) parse_url($sourceUrl, PHP_URL_PATH)))['text'];
    }

    /**
     * Ingest an image document using OCR
     *
     * @return IngestResult
     */
    public function ingestImageDocument(string $sourceUrl, string $title, AiDocumentMetadata $metadata, bool $force = false): array
    {
        $downloadUrl = $this->internalUrl($sourceUrl);
        if (!$this->isFileAccessible($downloadUrl)) {
            return $this->result('inaccessible', 'File not accessible (internal)');
        }

        // Also check public URL that OpenAI will use for OCR
        if (!$this->isFileAccessible($sourceUrl)) {
            return $this->result('inaccessible', 'File not accessible (public URL)');
        }

        $title = $this->truncateTitle($title);
        $existingDocument = $this->documentRepository->findBySourceUrl($sourceUrl);

        $fileHash = $this->documentHasher->hashUrl($downloadUrl);

        // Images without text: hash depends only on the file, so a version bump or a new title
        // does not trigger another (paid) OCR call. The legacy hash was the plain file hash.
        $noTextHash = $this->documentHasher->hashContent('no_text:' . $fileHash);
        if (
            !$force
            && $existingDocument !== null
            && $existingDocument->getChunks()->isEmpty()
            && in_array($existingDocument->getContentHash(), [$noTextHash, $fileHash], true)
        ) {
            $existingDocument->updateContentHash($noTextHash);
            $existingDocument->updateDetails($title, $metadata->toJson());
            $this->entityManager->flush();
            $this->entityManager->clear();

            return $this->result('unchanged', 'No text in image (unchanged)');
        }

        $contentHash = $this->contentHash($fileHash, $title, $metadata);
        if (!$force && $existingDocument !== null && $existingDocument->getContentHash() === $contentHash) {
            return $this->result('unchanged', 'Document unchanged');
        }

        // Extract text from image using OCR (use public URL for OpenAI Vision)
        $ocrResult = $this->imageOcrService->extractText($sourceUrl);
        $extractedText = trim($ocrResult['text']);

        if ($extractedText === '') {
            // Keep an empty document to prevent re-processing
            $this->storeDocument($existingDocument, $sourceUrl, $title, 'image', $metadata, $noTextHash, '');

            return $this->result('no_text', 'No text found in image');
        }

        return $this->storeDocument($existingDocument, $sourceUrl, $title, 'image', $metadata, $contentHash, $extractedText);
    }

    /**
     * Ingest a Strapi content item (article, notice, event, section page)
     *
     * @return IngestResult
     */
    public function ingestContentItem(AiContentItem $item, bool $force = false): array
    {
        $title = $this->truncateTitle($item->title);
        $content = $this->stripMarkdown($item->normalizedText);
        $contentHash = $this->contentHash($content, $title, $item->metadata);
        $existingDocument = $this->documentRepository->findBySourceUrl($item->url());

        if (!$force && $existingDocument !== null && $existingDocument->getContentHash() === $contentHash) {
            return $this->result('unchanged', 'Document unchanged');
        }

        return $this->storeDocument($existingDocument, $item->url(), $title, self::documentType($item->metadata), $item->metadata, $contentHash, $content);
    }

    /**
     * ai_documents.type of a content item: curated FAQ answers get their own type (ranking,
     * citation icon); every other Strapi entry is a web page.
     */
    public static function documentType(AiDocumentMetadata $metadata): string
    {
        return $metadata->type === AiDocumentMetadata::TYPE_FAQ ? AiDocumentMetadata::TYPE_FAQ : 'webpage';
    }

    /**
     * Targeted prune of ONE content type (metadata type, e.g. "aktualita") after re-extracting
     * just that type: its documents whose URL was not seen are deleted (unpublished, hidden,
     * expired, deleted, renamed slug). Guarded against a broken extraction, see PrunePlan::createScoped().
     *
     * @param array<string, true> $seenUrls URLs of that type seen in the extraction
     */
    public function pruneContentType(string $metadataType, array $seenUrls, bool $dryRun = false): PrunePlan
    {
        $plan = PrunePlan::createScoped(
            $this->documentRepository->findContentSourceUrlsByMetadataType($metadataType),
            $seenUrls,
            guarded: $metadataType !== AiDocumentMetadata::TYPE_FAQ,
        );

        if (!$plan->blocked && !$dryRun) {
            $this->documentRepository->deleteByIds(array_keys($plan->toDelete));
        }

        return $plan;
    }

    /**
     * @return bool true when a document was deleted
     */
    public function deleteBySourceUrl(string $sourceUrl): bool
    {
        return $this->documentRepository->deleteBySourceUrl($sourceUrl) > 0;
    }

    /**
     * @return array<string, true> source URLs of indexed content documents of one metadata type
     */
    public function contentSourceUrls(string $metadataType): array
    {
        return array_fill_keys(array_values($this->documentRepository->findContentSourceUrlsByMetadataType($metadataType)), true);
    }

    public function isIndexed(string $sourceUrl): bool
    {
        return $this->documentRepository->findBySourceUrl($sourceUrl) !== null;
    }

    /**
     * Record a failed image ingestion to prevent retrying on subsequent runs
     */
    public function recordFailedImage(string $sourceUrl, string $title, AiDocumentMetadata $metadata, string $errorMessage): void
    {
        if ($this->documentRepository->findBySourceUrl($sourceUrl) !== null) {
            return;
        }

        $this->entityManager->persist(new AiDocument(
            sourceUrl: $sourceUrl,
            title: $this->truncateTitle($title),
            type: 'image',
            contentHash: 'failed:' . md5($errorMessage),
            metadata: $metadata->toJson(),
        ));
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * Delete documents whose source URL was not seen in a complete ingest run.
     *
     * @param array<string, true> $seenUrls
     */
    public function prune(array $seenUrls, bool $force = false, bool $dryRun = false): PrunePlan
    {
        $plan = PrunePlan::create($this->documentRepository->findAllSourceUrls(), $seenUrls, $force, $this->documentRepository->findAllTypes());

        if (!$plan->blocked && !$dryRun) {
            $this->documentRepository->deleteByIds(array_keys($plan->toDelete));
        }

        return $plan;
    }

    /**
     * Text actually embedded for a chunk: document header + chunk text.
     */
    public static function embeddingText(string $header, string $chunkText): string
    {
        return $header . "\n\n" . $chunkText;
    }

    /**
     * Replace the document's chunks. All embeddings are generated first, so a failing
     * API call leaves the stored document (and its old hash) untouched for a retry.
     *
     * @return IngestResult
     */
    private function storeDocument(
        null|AiDocument $document,
        string $sourceUrl,
        string $title,
        string $type,
        AiDocumentMetadata $metadata,
        string $contentHash,
        string $text,
    ): array {
        $header = $metadata->chunkHeader($title);
        $chunks = $text === '' ? [] : $this->textChunker->chunkText($text, $this->textChunker->estimateTokens($header) + 2);

        $embedded = [];
        foreach ($chunks as $chunkData) {
            $chunkText = self::embeddingText($header, $chunkData['text']);
            $embedded[] = [$chunkData['index'], $chunkText, $this->embeddingService->generateEmbedding($chunkText)];
        }

        $isNew = $document === null;
        $connection = $this->entityManager->getConnection();

        // One transaction per document: the chat never sees it without chunks mid-replace,
        // and a failed insert keeps the previous version instead of an empty one.
        $connection->beginTransaction();
        try {
            if ($document === null) {
                $document = new AiDocument(
                    sourceUrl: $sourceUrl,
                    title: $title,
                    type: $type,
                    contentHash: $contentHash,
                    metadata: $metadata->toJson(),
                );
                $this->entityManager->persist($document);
            } else {
                foreach ($document->getChunks()->toArray() as $chunk) {
                    $document->getChunks()->removeElement($chunk);
                    $this->entityManager->remove($chunk);
                }
                $this->entityManager->flush();

                $document->updateContentHash($contentHash);
                $document->updateDetails($title, $metadata->toJson());
            }

            foreach ($embedded as $i => [$chunkIndex, $chunkText, $embeddingData]) {
                $chunk = new AiChunk(
                    document: $document,
                    content: $chunkText,
                    chunkIndex: $chunkIndex,
                    tokenCount: $this->textChunker->estimateTokens($chunkText),
                    metadata: null,
                );
                $this->entityManager->persist($chunk);
                $document->addChunk($chunk);

                $embedding = new AiEmbedding(
                    chunk: $chunk,
                    vectorArray: $embeddingData['embedding'],
                    model: $embeddingData['model'],
                    dimensions: $embeddingData['dimensions'],
                );
                $this->entityManager->persist($embedding);
                $chunk->setEmbedding($embedding);

                // Flush every 10 chunks to avoid memory issues
                if (($i + 1) % 10 === 0) {
                    $this->entityManager->flush();
                }
            }

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        } finally {
            // Free memory, and never leave half-written entities for the next document's flush
            $this->entityManager->clear();
        }

        $chunksCreated = count($embedded);

        return $this->result($isNew ? 'created' : 'updated', sprintf('Processed %d chunks', $chunksCreated), $chunksCreated);
    }

    private function contentHash(string $content, string $title, AiDocumentMetadata $metadata): string
    {
        return $this->documentHasher->hashContent(implode("\n", [
            self::INGESTION_VERSION,
            $title,
            $metadata->toJson(),
            $content,
        ]));
    }

    /**
     * @param 'created'|'updated'|'unchanged'|'inaccessible'|'no_text'|'skipped' $status
     * @return IngestResult
     */
    private function result(string $status, string $message, int $chunksCreated = 0): array
    {
        return ['status' => $status, 'message' => $message, 'chunks_created' => $chunksCreated];
    }

    private function truncateTitle(string $title): string
    {
        return mb_substr(trim($title), 0, self::TITLE_MAX_LENGTH);
    }

    private function internalUrl(string $publicUrl): string
    {
        return str_replace(AiContentExtractor::PUBLIC_BASE_URL, 'http://frontend:80', $publicUrl);
    }

    /**
     * Check if a file URL is accessible (returns 2xx status)
     */
    private function isFileAccessible(string $url): bool
    {
        try {
            $response = $this->httpClient->request('HEAD', $url, [
                'timeout' => 10,
            ]);

            return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Strip markdown formatting from text to create cleaner embeddings.
     * Links are kept as markdown so URLs of attachments stay in the indexed text.
     */
    private function stripMarkdown(string $text): string
    {
        // Protect links from the emphasis/underscore rules below (file names contain "_")
        $links = [];
        $text = preg_replace_callback('/!?\[([^\]]*)\]\(([^)\s]+)\)/', static function (array $m) use (&$links): string {
            if (str_starts_with($m[0], '!')) {
                return $m[1]; // image -> alt text
            }
            $links[] = sprintf('[%s](%s)', $m[1], $m[2]);

            return "\u{E000}" . (count($links) - 1) . "\u{E001}";
        }, $text) ?? $text;

        // Remove code blocks (```code```)
        $text = preg_replace('/```[\s\S]*?```/', '', $text) ?? $text;

        // Remove inline code (`code` -> code)
        $text = preg_replace('/`([^`]+)`/', '$1', $text) ?? $text;

        // Remove reference-style links [text][ref]
        $text = preg_replace('/\[([^\]]+)\]\[[^\]]*\]/', '$1', $text) ?? $text;

        // Remove link references [ref]: url
        $text = preg_replace('/^\[[^\]]+\]:\s*\S+.*$/m', '', $text) ?? $text;

        // Convert headers to emphasized text (### Header -> Header:)
        $text = preg_replace('/^#{1,6}\s*(.+)$/m', '$1:', $text) ?? $text;

        // Remove bold markers (**text** or __text__ -> text)
        $text = preg_replace('/\*\*([^*]+)\*\*/', '$1', $text) ?? $text;
        $text = preg_replace('/__([^_]+)__/', '$1', $text) ?? $text;

        // Remove italic markers (*text* or _text_ -> text) - careful not to match list items
        $text = preg_replace('/(?<![*\s])\*([^*\n]+)\*(?![*])/', '$1', $text) ?? $text;
        $text = preg_replace('/(?<![_\s])_([^_\n]+)_(?![_])/', '$1', $text) ?? $text;

        // Remove strikethrough (~~text~~ -> text)
        $text = preg_replace('/~~([^~]+)~~/', '$1', $text) ?? $text;

        // Convert unordered lists to readable text
        $text = preg_replace('/^[\s]*[-*+]\s+/m', '• ', $text) ?? $text;

        // Convert ordered lists to readable text
        $text = preg_replace('/^[\s]*(\d+)\.\s+/m', '$1. ', $text) ?? $text;

        // Remove blockquotes (> text -> text)
        $text = preg_replace('/^>\s*/m', '', $text) ?? $text;

        // Remove horizontal rules (---, ***, ___)
        $text = preg_replace('/^[-*_]{3,}$/m', '', $text) ?? $text;

        // Remove HTML tags if any
        $text = strip_tags($text);

        // Restore links
        $text = preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', static fn (array $m): string => $links[(int) $m[1]] ?? '', $text) ?? $text;

        // Normalize multiple spaces
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;

        // Trim each line, keep paragraph structure with single blank lines
        $text = preg_replace('/^ +| +$/m', '', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
