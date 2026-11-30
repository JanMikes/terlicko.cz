<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Terlicko\Web\Services\Ai\VectorSearchService;

final class VectorSearchServiceTest extends TestCase
{
    public function testThresholdKeepsKeywordHitsAndFusedOrder(): void
    {
        $results = [
            ['chunk_id' => 'keyword-only', 'distance' => 999.0, 'keyword_rank' => 2.0],
            ['chunk_id' => 'close', 'distance' => 0.30, 'keyword_rank' => 0.0],
            ['chunk_id' => 'far-vector-only', 'distance' => 0.90, 'keyword_rank' => 0.0],
            ['chunk_id' => 'far-with-keyword', 'distance' => '0.95', 'keyword_rank' => '1'],
        ];

        $kept = VectorSearchService::applyThresholdAndLimit($results, 0.65, 0, 20);

        self::assertSame(['keyword-only', 'close', 'far-with-keyword'], array_column($kept, 'chunk_id'));
    }

    public function testMinResultsFillsWithBestDroppedHitsInOrder(): void
    {
        $results = [
            ['chunk_id' => 'far-1', 'distance' => 0.90, 'keyword_rank' => 0.0],
            ['chunk_id' => 'close', 'distance' => 0.30, 'keyword_rank' => 0.0],
            ['chunk_id' => 'far-2', 'distance' => 0.91, 'keyword_rank' => 0.0],
            ['chunk_id' => 'far-3', 'distance' => 0.92, 'keyword_rank' => 0.0],
        ];

        $kept = VectorSearchService::applyThresholdAndLimit($results, 0.65, 3, 20);

        self::assertSame(['far-1', 'close', 'far-2'], array_column($kept, 'chunk_id'));
    }

    public function testLimitIsApplied(): void
    {
        $results = array_map(static fn (int $i): array => ['chunk_id' => "c$i", 'distance' => 0.1, 'keyword_rank' => 0.0], range(1, 30));

        self::assertCount(20, VectorSearchService::applyThresholdAndLimit($results, 0.65, 5, 20));
    }

    public function testDuplicateUploadsOfSameTextKeepOnlyBestRanked(): void
    {
        $results = [
            ['chunk_id' => 'a', 'content' => "Dokument: plakát 1\nZveřejněno: 01.11.2026\n\nFARMÁŘSKÉ TRHY 22. 11."],
            ['chunk_id' => 'b', 'content' => "Dokument: Zastupitelstvo\n\nStarosta: Jan Novák"],
            ['chunk_id' => 'c', 'content' => "Dokument: plakát 1 (kopie)\nZveřejněno: 03.11.2026\n\nFarmářské   trhy 22. 11."],
            ['chunk_id' => 'd', 'content' => "Dokument: prázdný"],
            ['chunk_id' => 'e', 'content' => "Dokument: jiný prázdný"],
        ];

        $kept = VectorSearchService::dropDuplicateContent($results);

        self::assertSame(['a', 'b', 'd', 'e'], array_column($kept, 'chunk_id'));
    }

    public function testExpandQueryMatchesWholeWordsOnly(): void
    {
        // "rozpočet" contains "počet" but must not get the population expansion
        self::assertStringNotContainsString('obyvatel', VectorSearchService::expandQuery('rozpočet obce na rok 2026'));
        self::assertStringNotContainsString('obyvatel', VectorSearchService::expandQuery('schválený rozpočet'));

        self::assertStringContainsString('obyvatel', VectorSearchService::expandQuery('počet obyvatel'));
        self::assertStringContainsString('obyvatel', VectorSearchService::expandQuery('jaký je počet?'));
        // Stemmed word still matches its key ("sportu" -> "sport")
        self::assertStringContainsString('tělovýchova', VectorSearchService::expandQuery('informace o sportu'));
    }

    public function testFaqAnswerWinsANearTie(): void
    {
        // Both pipelines rank the PDF one place above the FAQ answer
        $pipeline = [
            ['chunk_id' => 'pdf', 'document_type' => 'pdf', 'distance' => 0.30, 'keyword_rank' => 0.0],
            ['chunk_id' => 'faq', 'document_type' => 'faq', 'distance' => 0.31, 'keyword_rank' => 0.0],
        ];

        $merged = VectorSearchService::mergeWithRRF($pipeline, $pipeline);

        self::assertSame(['faq', 'pdf'], array_column($merged, 'chunk_id'));
    }

    public function testLowRankedFaqAnswerDoesNotJumpOverTheBestHit(): void
    {
        $pipeline = [['chunk_id' => 'best', 'document_type' => 'webpage', 'distance' => 0.2, 'keyword_rank' => 1.0]];
        for ($i = 1; $i <= 10; $i++) {
            $pipeline[] = ['chunk_id' => "pdf$i", 'document_type' => 'pdf', 'distance' => 0.4, 'keyword_rank' => 0.0];
        }
        $pipeline[] = ['chunk_id' => 'faq', 'document_type' => 'faq', 'distance' => 0.5, 'keyword_rank' => 0.0];

        $order = array_column(VectorSearchService::mergeWithRRF($pipeline, $pipeline), 'chunk_id');

        self::assertSame('best', $order[0]);
        self::assertGreaterThan(1, array_search('faq', $order, true));
    }
}
