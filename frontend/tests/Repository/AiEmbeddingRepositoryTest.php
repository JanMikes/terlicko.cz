<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Repository;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Terlicko\Web\Repository\AiEmbeddingRepository;
use Terlicko\Web\Services\Ai\VectorSearchService;

final class AiEmbeddingRepositoryTest extends KernelTestCase
{
    public function testKeywordPatternsSkipMunicipalityName(): void
    {
        $patterns = AiEmbeddingRepository::extractKeywordPatterns('svoz odpadů Těrlicko Těrlicku terlicko těrlický');

        self::assertSame(['svoz', 'odpad'], $patterns);
        self::assertSame([], AiEmbeddingRepository::extractKeywordPatterns('obec Těrlicko'));
    }

    public function testShortTermsMatchWholeWordsLongOnesAsPrefix(): void
    {
        self::assertSame(['tj', 'les', 'odpad:*'], AiEmbeddingRepository::buildTsQueryTerms(['tj', 'les', 'odpad']));
    }

    public function testHybridSearchFindsUnaccentedKeywordHitsAndReturnsMetadata(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        /** @var AiEmbeddingRepository $repository */
        $repository = $container->get(AiEmbeddingRepository::class);

        $close = $this->insertChunk($connection, 'Úřední hodiny obecního úřadu jsou v pondělí a ve středu.', 0, '{"type":"webpage"}');
        $dump = $this->insertChunk($connection, 'Sběrný dvůr a skládka mají v sobotu otevřeno do 12 hodin.', 1, '{"type":"aktualita","published_at":"2026-05-01"}');
        $nameOnly = $this->insertChunk($connection, 'Obec Těrlicko leží u přehrady.', 2, null);

        // Query typed without diacritics, municipality name appended as the normalizer does
        $results = $repository->findSimilarChunksHybrid($this->vector(0), 'skladka sobota Terlicko', 10);
        $byId = array_column($results, null, 'chunk_id');

        self::assertArrayHasKey($dump, $byId);
        self::assertGreaterThan(0, (float) $byId[$dump]['keyword_rank'], 'unaccented "skladka" matches "skládka"');
        self::assertSame('{"type":"aktualita","published_at":"2026-05-01"}', $byId[$dump]['metadata']);
        self::assertEqualsWithDelta(1.0, (float) $byId[$dump]['distance'], 0.0001, 'keyword hits carry their real distance');
        self::assertSame(0.0, (float) $byId[$nameOnly]['keyword_rank'], '"Terlicko" alone is not a keyword match');
        self::assertSame(0.0, (float) $byId[$close]['keyword_rank']);

        // The keyword hit survives the distance threshold, the far vector-only hit does not
        $kept = array_column(VectorSearchService::applyThresholdAndLimit($results, 0.65, 0, 20), 'chunk_id');
        self::assertContains($dump, $kept);
        self::assertContains($close, $kept);
        self::assertNotContains($nameOnly, $kept);
    }

    private function insertChunk(Connection $connection, string $content, int $axis, ?string $metadata): string
    {
        $documentId = Uuid::uuid4()->toString();
        $chunkId = Uuid::uuid4()->toString();

        $connection->executeStatement(
            "INSERT INTO ai_documents (id, source_url, title, type, content_hash, metadata, created_at, updated_at)
             VALUES (:id, 'https://example.test/doc', 'Doc', 'webpage', 'hash', :metadata, NOW(), NOW())",
            ['id' => $documentId, 'metadata' => $metadata],
        );
        $connection->executeStatement(
            'INSERT INTO ai_chunks (id, document_id, content, chunk_index, token_count, metadata, created_at)
             VALUES (:id, :document_id, :content, 0, 10, NULL, NOW())',
            ['id' => $chunkId, 'document_id' => $documentId, 'content' => $content],
        );
        $connection->executeStatement(
            "INSERT INTO ai_embeddings (id, chunk_id, vector, model, dimensions, created_at)
             VALUES (:id, :chunk_id, :vector::vector, 'test', 1536, NOW())",
            ['id' => Uuid::uuid4()->toString(), 'chunk_id' => $chunkId, 'vector' => '[' . implode(',', $this->vector($axis)) . ']'],
        );

        return $chunkId;
    }

    /**
     * Unit vector along one axis: axis 0 is the query, other axes are orthogonal (cosine distance 1).
     *
     * @return array<int, float>
     */
    private function vector(int $axis): array
    {
        $vector = array_fill(0, 1536, 0.0);
        $vector[$axis] = 1.0;

        return $vector;
    }
}
