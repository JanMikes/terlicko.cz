<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

/**
 * Splits text into embedding-sized chunks.
 *
 * Prefers natural boundaries, in this order: legal-structure headings ("Čl. 3", "Článek 3", "§ 5",
 * "ČÁST", "HLAVA", numbered and markdown headings), paragraphs, lines, sentences, words.
 * Line breaks are kept inside chunks.
 */
readonly final class TextChunker
{
    // A heading starts a new chunk once the current chunk is at least this full
    private const float HEADING_BREAK_RATIO = 0.4;

    private const string HEADING_PATTERN = '/^(?:#{1,6}\s|Čl\.\s*\d|Článek\s+\d|§\s*\d|(?:ČÁST|HLAVA|Část|Hlava)\s+[\dIVXLC]|\d{1,2}(?:\.\d{1,2})*\.?\s+\p{Lu})/u';

    public function __construct(
        private int $chunkSize,
        private int $chunkOverlap,
    ) {
    }

    /**
     * Split text into chunks with overlap
     *
     * @param int $reservedTokens Tokens reserved per chunk for a header added later
     * @return array<array{text: string, token_count: int, index: int}>
     */
    public function chunkText(string $text, int $reservedTokens = 0): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $maxTokens = max(50, $this->chunkSize - $reservedTokens);

        $chunks = [];
        foreach ($this->pack($this->units($text, $maxTokens), $maxTokens) as $index => $chunkText) {
            $chunkText = TextSanitizer::sanitizeUtf8($chunkText);
            $chunks[] = [
                'text' => $chunkText,
                'token_count' => $this->estimateTokens($chunkText),
                'index' => $index,
            ];
        }

        return $chunks;
    }

    /**
     * Break text into units that each fit into a chunk, remembering how a unit joins its predecessor.
     *
     * @return list<array{text: string, joiner: string, heading: bool}>
     */
    private function units(string $text, int $maxTokens): array
    {
        $units = [];

        foreach (preg_split('/\n\s*\n/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $paragraph) {
            // A heading line inside a paragraph starts a new block
            $blocks = [];
            foreach (explode("\n", trim($paragraph)) as $line) {
                if ($blocks === [] || $this->isHeading($line)) {
                    $blocks[] = $line;
                } else {
                    $blocks[count($blocks) - 1] .= "\n" . $line;
                }
            }

            foreach ($blocks as $i => $block) {
                $this->addUnit($units, $block, $i === 0 ? "\n\n" : "\n", $this->isHeading($block), $maxTokens);
            }
        }

        return $units;
    }

    /**
     * @param list<array{text: string, joiner: string, heading: bool}> $units
     */
    private function addUnit(array &$units, string $text, string $joiner, bool $heading, int $maxTokens): void
    {
        if ($this->estimateTokens($text) <= $maxTokens) {
            $units[] = ['text' => $text, 'joiner' => $joiner, 'heading' => $heading];
            return;
        }

        // Too long: split into lines, then sentences, then words
        $lines = explode("\n", $text);
        if (count($lines) > 1) {
            foreach ($lines as $i => $line) {
                $this->addUnit($units, $line, $i === 0 ? $joiner : "\n", $i === 0 && $heading, $maxTokens);
            }
            return;
        }

        $sentences = $this->splitIntoSentences($text);
        if (count($sentences) > 1) {
            foreach ($sentences as $i => $sentence) {
                $this->addUnit($units, $sentence, $i === 0 ? $joiner : ' ', $i === 0 && $heading, $maxTokens);
            }
            return;
        }

        foreach ($this->splitLongText($text, $maxTokens) as $i => $piece) {
            $units[] = ['text' => $piece, 'joiner' => $i === 0 ? $joiner : ' ', 'heading' => $i === 0 && $heading];
        }
    }

    /**
     * Greedily pack units into chunks
     *
     * @param list<array{text: string, joiner: string, heading: bool}> $units
     * @return list<string>
     */
    private function pack(array $units, int $maxTokens): array
    {
        $chunks = [];
        $current = '';

        foreach ($units as $unit) {
            if ($current === '') {
                $current = $unit['text'];
                continue;
            }

            $currentTokens = $this->estimateTokens($current);
            $overflows = $currentTokens + $this->estimateTokens($unit['joiner'] . $unit['text']) > $maxTokens;
            $headingBreak = $unit['heading'] && $currentTokens >= $maxTokens * self::HEADING_BREAK_RATIO;

            if (!$overflows && !$headingBreak) {
                $current .= $unit['joiner'] . $unit['text'];
                continue;
            }

            $chunks[] = trim($current);

            // Overlap only when cutting through running text, not at a heading boundary
            $overlap = $unit['heading'] ? '' : $this->getOverlapText($current, $this->chunkOverlap);
            $current = $overlap !== '' && $this->estimateTokens($overlap . ' ' . $unit['text']) <= $maxTokens
                ? $overlap . $unit['joiner'] . $unit['text']
                : $unit['text'];
        }

        if (trim($current) !== '') {
            $chunks[] = trim($current);
        }

        return $chunks;
    }

    private function isHeading(string $line): bool
    {
        return preg_match(self::HEADING_PATTERN, ltrim($line)) === 1;
    }

    /**
     * Split on sentence ends followed by an uppercase letter, so "Čl. 5", "odst. 2" or "1. 1. 2026" stay intact.
     *
     * @return array<string>
     */
    private function splitIntoSentences(string $text): array
    {
        $sentences = preg_split('/(?<=[.!?])\s+(?=[\p{Lu}„"(])/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return $sentences ?: [$text];
    }

    /**
     * Split long text (exceeding chunk size) into smaller pieces by words
     *
     * @return list<string>
     */
    private function splitLongText(string $text, int $maxTokens): array
    {
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
        $pieces = [];
        $current = '';

        // Use a slightly smaller target to leave room for safety margin
        $targetSize = (int) ($maxTokens * 0.9);

        foreach ($words as $word) {
            if ($current !== '' && $this->estimateTokens($current . ' ' . $word) > $targetSize) {
                $pieces[] = $current;
                $current = '';
            }

            // A single word longer than the target is hard-cut
            while ($this->estimateTokens($word) > $targetSize) {
                $pieces[] = mb_substr($word, 0, $targetSize * 2);
                $word = mb_substr($word, $targetSize * 2);
            }

            $current .= ($current === '' ? '' : ' ') . $word;
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * Estimate token count for Czech text
     *
     * Uses mb_strlen for accurate character count (Czech diacritics are multi-byte).
     * Czech text averages ~2 characters per token due to longer words and diacritics.
     */
    public function estimateTokens(string $text): int
    {
        return max(1, (int) (mb_strlen($text) / 2));
    }

    /**
     * Get last N tokens worth of text for overlap
     */
    private function getOverlapText(string $text, int $overlapTokens): string
    {
        if ($overlapTokens <= 0) {
            return '';
        }

        // ~2 characters per token for Czech text
        $estimatedChars = $overlapTokens * 2;
        $textLength = mb_strlen($text);

        if ($textLength <= $estimatedChars) {
            return $text;
        }

        // Get last N characters, but try to break at a sentence or line boundary
        $overlapText = mb_substr($text, -$estimatedChars);

        $sentenceStart = max(
            mb_strrpos($overlapText, '. ') ?: 0,
            mb_strrpos($overlapText, '! ') ?: 0,
            mb_strrpos($overlapText, '? ') ?: 0,
            mb_strrpos($overlapText, "\n") ?: 0,
        );

        if ($sentenceStart > 0) {
            $overlapText = mb_substr($overlapText, $sentenceStart + 1);
        }

        return trim($overlapText);
    }
}
