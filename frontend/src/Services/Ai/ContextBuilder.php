<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

readonly final class ContextBuilder
{
    /**
     * Budget in ESTIMATED tokens (chars / 2, deliberately pessimistic for Czech).
     * ~24k characters: room for 10+ full chunks instead of the 1–2 the old 2000 allowed.
     */
    public const int DEFAULT_MAX_TOKENS = 12000;

    /** More chunks of one long PDF crowd out other documents without adding new facts. */
    private const int MAX_CHUNKS_PER_SOURCE = 3;

    private const array TYPE_LABELS = [
        'aktualita' => 'aktualita',
        'uredni_deska' => 'úřední deska',
        'kalendar_akci' => 'kalendář akcí',
        'sekce' => 'stránka webu',
        'stranka' => 'stránka webu',
        'webpage' => 'stránka webu',
        'faq' => 'ověřená odpověď úřadu',
        'pdf' => 'dokument PDF',
        'image' => 'obrázek (přepis textu)',
    ];

    /**
     * Build the LLM context from search results.
     *
     * Every distinct source URL gets ONE number, used both in the context label
     * (`[Zdroj N …]`) and as `index` in the returned sources — the model cites `[[N]]`
     * and the UI resolves N through that index, never through list position.
     *
     * @param array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata?: string|null}> $searchResults
     * @return array{context: string, sources: list<array{index: int, url: string, title: string, type: string}>}
     */
    public function buildContext(array $searchResults, int $maxTokens = self::DEFAULT_MAX_TOKENS): array
    {
        $contextParts = [];
        /** @var array<string, array{index: int, url: string, title: string, type: string}> $sourcesByUrl */
        $sourcesByUrl = [];
        /** @var array<string, int> $chunksPerUrl */
        $chunksPerUrl = [];
        $currentTokens = 0;

        foreach ($searchResults as $result) {
            $url = $result['source_url'];

            if (($chunksPerUrl[$url] ?? 0) >= self::MAX_CHUNKS_PER_SOURCE) {
                continue;
            }

            $index = isset($sourcesByUrl[$url]) ? $sourcesByUrl[$url]['index'] : count($sourcesByUrl) + 1;
            $metadata = $this->decodeMetadata($result['metadata'] ?? null);

            $formattedChunk = $this->header($index, $result['title'], $result['document_type'], $url, $metadata)
                . "\n" . $this->cleanChunkContent($result['content']);
            $chunkTokens = $this->estimateTokens($formattedChunk);

            // Skip (not stop): a smaller, later chunk may still fit
            if ($currentTokens + $chunkTokens > $maxTokens) {
                continue;
            }

            $contextParts[] = $formattedChunk;
            $currentTokens += $chunkTokens;
            $chunksPerUrl[$url] = ($chunksPerUrl[$url] ?? 0) + 1;

            $sourcesByUrl[$url] ??= [
                'index' => $index,
                'url' => $url,
                'title' => $result['title'],
                'type' => $result['document_type'],
            ];
        }

        return [
            'context' => implode("\n\n---\n\n", $contextParts),
            'sources' => array_values($sourcesByUrl),
        ];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function header(int $index, string $title, string $documentType, string $url, array $metadata): string
    {
        $type = is_string($metadata['type'] ?? null) ? $metadata['type'] : $documentType;
        $parts = ["Zdroj {$index}: {$title}", self::TYPE_LABELS[$type] ?? $type];

        if (is_string($metadata['parent_title'] ?? null) && $metadata['parent_title'] !== '') {
            $parts[] = 'příloha k: ' . $metadata['parent_title'];
        }
        foreach (['published_at' => 'zveřejněno', 'event_date' => 'termín akce', 'valid_until' => 'platí do'] as $key => $label) {
            $date = $this->formatDate($metadata[$key] ?? null);
            if ($date !== null) {
                $parts[] = "{$label} {$date}";
            }
        }
        $parts[] = $url;

        return '[' . implode(' | ', $parts) . ']';
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }

    private function formatDate(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format('j. n. Y');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Clean chunk content for better context quality
     * - Removes excessive markdown formatting
     * - Normalizes whitespace
     */
    private function cleanChunkContent(string $content): string
    {
        // Remove markdown heading markers (keep the text)
        $content = preg_replace('/^#{1,6}\s*/m', '', $content) ?? $content;

        // Remove bold/italic markers (keep the text)
        $content = preg_replace('/\*{1,2}([^*]+)\*{1,2}/', '$1', $content) ?? $content;

        // Code fences (OCR output of older ingests) are noise for the model
        $content = preg_replace('/^\s*```[a-z]*\s*$/mi', '', $content) ?? $content;

        // Normalize multiple newlines to double newlines
        $content = preg_replace('/\n{3,}/', "\n\n", $content) ?? $content;

        return trim($content);
    }

    /**
     * Estimate token count for Czech text (~2 characters per token, pessimistic).
     */
    private function estimateTokens(string $text): int
    {
        return max(1, (int) (mb_strlen($text) / 2));
    }
}
