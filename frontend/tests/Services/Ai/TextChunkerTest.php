<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Terlicko\Web\Services\Ai\TextChunker;

final class TextChunkerTest extends TestCase
{
    public function testShortTextIsOneChunkWithLineBreaksKept(): void
    {
        $chunks = (new TextChunker(1000, 100))->chunkText("Řádek jedna\nŘádek dva\n\nOdstavec dva");

        self::assertCount(1, $chunks);
        self::assertSame("Řádek jedna\nŘádek dva\n\nOdstavec dva", $chunks[0]['text']);
    }

    public function testSplitsAtLegalArticleHeadings(): void
    {
        $article = static fn (string $heading): string => $heading . "\n" . str_repeat('Obec stanoví poplatek ve výši dle sazebníku. ', 6);
        $text = implode("\n", [
            $article('Čl. 1 Úvodní ustanovení'),
            $article('Čl. 2 Poplatník'),
            $article('Článek 3 Sazba poplatku'),
            $article('§ 4 Splatnost'),
        ]);

        // each article ~140 tokens, chunk size 200: a heading must start a new chunk
        $chunks = (new TextChunker(200, 20))->chunkText($text);

        self::assertCount(4, $chunks);
        self::assertStringStartsWith('Čl. 1 Úvodní ustanovení', $chunks[0]['text']);
        self::assertStringStartsWith('Čl. 2 Poplatník', $chunks[1]['text']);
        self::assertStringStartsWith('Článek 3 Sazba poplatku', $chunks[2]['text']);
        self::assertStringStartsWith('§ 4 Splatnost', $chunks[3]['text']);
        self::assertSame([0, 1, 2, 3], array_column($chunks, 'index'));
    }

    public function testPrefersParagraphBoundaries(): void
    {
        $paragraph = static fn (string $name): string => $name . ' ' . str_repeat('slovo ', 50);
        $text = $paragraph('První') . "\n\n" . $paragraph('Druhý') . "\n\n" . $paragraph('Třetí');

        $chunks = (new TextChunker(400, 0))->chunkText($text);

        foreach ($chunks as $chunk) {
            // no paragraph is cut in half
            self::assertMatchesRegularExpression('/^(První|Druhý|Třetí)/u', $chunk['text']);
        }
    }

    public function testDoesNotSplitSentencesAtAbbreviationsOrDates(): void
    {
        $sentence = 'Podle Čl. 5 odst. 2 vyhlášky č. 3/2025 platné od 1. 1. 2026 se platí poplatek. ';
        $chunks = (new TextChunker(100, 0))->chunkText(str_repeat($sentence, 6));

        self::assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            self::assertStringStartsWith('Podle Čl. 5', $chunk['text']);
        }
    }

    public function testChunksRespectSizeWithReservedHeaderTokens(): void
    {
        $chunker = new TextChunker(200, 20);
        $chunks = $chunker->chunkText(str_repeat('Věta o obecním úřadu a jeho činnosti. ', 100), 50);

        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(150, $chunk['token_count']);
        }
    }
}
