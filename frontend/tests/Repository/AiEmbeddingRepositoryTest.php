<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Repository;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Terlicko\Web\Repository\AiEmbeddingRepository;
use Terlicko\Web\Services\Ai\VectorSearchService;
use Terlicko\Web\Tests\InsertsAiChunks;

final class AiEmbeddingRepositoryTest extends KernelTestCase
{
    use InsertsAiChunks;

    public function testKeywordPatternsSkipMunicipalityName(): void
    {
        $patterns = AiEmbeddingRepository::extractKeywordPatterns('svoz odpadů Těrlicko Těrlicku terlicko těrlický');

        self::assertSame(['svoz', 'odpad'], $patterns);
        self::assertSame([], AiEmbeddingRepository::extractKeywordPatterns('obec Těrlicko'));
    }

    public function testHybridSearchFindsUnaccentedKeywordHitsOutsideVectorTop100(): void
    {
        [$connection, $repository] = $this->services();

        // 110 unrelated chunks right on the query vector push the keyword chunk out of the vector top 100
        $this->insertFillerChunks($connection, 110);
        $dump = $this->insertChunk($connection, 'Sběrný dvůr a skládka mají v sobotu otevřeno do 12 hodin.', 1, '{"type":"aktualita","published_at":"2026-05-01"}');
        $nameOnly = $this->insertChunk($connection, 'Obec Těrlicko leží u přehrady.', 2);

        // Typed without diacritics, municipality name appended as the normalizer does
        $results = $repository->findSimilarChunksHybrid(self::axisVector(0), 'skladka sobota Terlicko', 20);
        $byId = array_column($results, null, 'chunk_id');

        self::assertArrayHasKey($dump, $byId, 'keyword-only hit is returned');
        self::assertGreaterThan(0, (float) $byId[$dump]['keyword_rank'], 'unaccented "skladka" matches "skládka"');
        self::assertEqualsWithDelta(1.0, (float) $byId[$dump]['distance'], 0.0001, 'keyword-only hits carry their real distance');
        self::assertSame('{"type":"aktualita","published_at":"2026-05-01"}', $byId[$dump]['metadata']);
        self::assertArrayNotHasKey($nameOnly, $byId, '"Terlicko" alone is not a keyword match');

        // The keyword hit survives the distance threshold
        $kept = array_column(VectorSearchService::applyThresholdAndLimit($results, 0.65, 0, 20), 'chunk_id');
        self::assertContains($dump, $kept);
    }

    public function testFarVectorOnlyHitHasNoKeywordRank(): void
    {
        [$connection, $repository] = $this->services();

        $close = $this->insertChunk($connection, 'Úřední hodiny obecního úřadu jsou v pondělí a ve středu.', 0);
        $far = $this->insertChunk($connection, 'Obec Těrlicko leží u přehrady.', 2);

        $results = $repository->findSimilarChunksHybrid(self::axisVector(0), 'skladka Terlicko', 10);
        $byId = array_column($results, null, 'chunk_id');

        self::assertSame(0.0, (float) $byId[$far]['keyword_rank']);
        $kept = array_column(VectorSearchService::applyThresholdAndLimit($results, 0.65, 0, 20), 'chunk_id');
        self::assertSame([$close], $kept);
    }

    public function testShortTermsMatchWholeWordsAndOddCharactersAreSafe(): void
    {
        [$connection, $repository] = $this->services();

        $club = $this->insertChunk($connection, 'TJ Sokol pořádá turnaj.', 1);
        $dump = $this->insertChunk($connection, 'Tjeden je ale jiné slovo.', 2);

        $results = $repository->findSimilarChunksHybrid(self::axisVector(0), 'tj 10½ ǅ m² Ⅻ', 10);
        $byId = array_column($results, null, 'chunk_id');

        self::assertGreaterThan(0, (float) $byId[$club]['keyword_rank']);
        self::assertSame(0.0, (float) $byId[$dump]['keyword_rank'], '"tj" is not a prefix match');
    }

    /**
     * @return array{Connection, AiEmbeddingRepository}
     */
    private function services(): array
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        /** @var AiEmbeddingRepository $repository */
        $repository = $container->get(AiEmbeddingRepository::class);

        return [$connection, $repository];
    }
}
