<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * Inserts AI documents/chunks/embeddings with axis-aligned unit vectors:
 * a chunk on axis 0 has cosine distance 0 to a query on axis 0, any other axis distance 1.
 */
trait InsertsAiChunks
{
    private function insertChunk(Connection $connection, string $content, int $axis, ?string $metadata = null, string $type = 'webpage'): string
    {
        $documentId = Uuid::uuid4()->toString();
        $chunkId = Uuid::uuid4()->toString();

        $connection->executeStatement(
            "INSERT INTO ai_documents (id, source_url, title, type, content_hash, metadata, created_at, updated_at)
             VALUES (:id, 'https://example.test/doc', 'Doc', :type, 'hash', :metadata, NOW(), NOW())",
            ['id' => $documentId, 'type' => $type, 'metadata' => $metadata],
        );
        $connection->executeStatement(
            'INSERT INTO ai_chunks (id, document_id, content, chunk_index, token_count, metadata, created_at)
             VALUES (:id, :document_id, :content, 0, 10, NULL, NOW())',
            ['id' => $chunkId, 'document_id' => $documentId, 'content' => $content],
        );
        $connection->executeStatement(
            "INSERT INTO ai_embeddings (id, chunk_id, vector, model, dimensions, created_at)
             VALUES (:id, :chunk_id, :vector::vector, 'test', 1536, NOW())",
            ['id' => Uuid::uuid4()->toString(), 'chunk_id' => $chunkId, 'vector' => '[' . implode(',', self::axisVector($axis)) . ']'],
        );

        return $chunkId;
    }

    /**
     * Many unrelated chunks right on the query vector (axis 0), filling the vector top 100.
     */
    private function insertFillerChunks(Connection $connection, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->insertChunk($connection, "Výplňový text číslo $i bez souvislosti.", 0);
        }
    }

    /**
     * @return array<int, float>
     */
    private static function axisVector(int $axis): array
    {
        $vector = array_fill(0, 1536, 0.0);
        $vector[$axis] = 1.0;

        return $vector;
    }
}
