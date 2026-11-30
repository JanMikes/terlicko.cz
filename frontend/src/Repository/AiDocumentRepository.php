<?php

declare(strict_types=1);

namespace Terlicko\Web\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Terlicko\Web\Entity\AiDocument;

/**
 * @extends ServiceEntityRepository<AiDocument>
 */
final class AiDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiDocument::class);
    }

    /**
     * Find document by source URL
     */
    public function findBySourceUrl(string $sourceUrl): ?AiDocument
    {
        /** @var AiDocument|null */
        return $this->createQueryBuilder('d')
            ->where('d.sourceUrl = :sourceUrl')
            ->setParameter('sourceUrl', $sourceUrl)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Check if document has changed by comparing content hash
     */
    public function hasDocumentChanged(string $sourceUrl, string $currentHash): bool
    {
        $document = $this->findBySourceUrl($sourceUrl);

        if ($document === null) {
            return true; // New document
        }

        return $document->getContentHash() !== $currentHash;
    }

    /**
     * @return array<string, string> document id => source URL
     */
    public function findAllSourceUrls(): array
    {
        /** @var array<string, string> */
        return $this->getEntityManager()->getConnection()
            ->executeQuery('SELECT id, source_url FROM ai_documents')
            ->fetchAllKeyValue();
    }

    /**
     * @return array<string, string> document id => type (pdf, image, webpage)
     */
    public function findAllTypes(): array
    {
        /** @var array<string, string> */
        return $this->getEntityManager()->getConnection()
            ->executeQuery('SELECT id, type FROM ai_documents')
            ->fetchAllKeyValue();
    }

    /**
     * Content documents (Strapi entries, not files) of one metadata type, e.g. "aktualita".
     * The type lives in the metadata JSON; decoded in PHP so a malformed row never breaks the query.
     *
     * @return array<string, string> document id => source URL
     */
    public function findContentSourceUrlsByMetadataType(string $metadataType): array
    {
        $rows = $this->getEntityManager()->getConnection()
            ->executeQuery("SELECT id, source_url, metadata FROM ai_documents WHERE type IN ('webpage', 'faq')")
            ->fetchAllAssociative();

        $urls = [];
        foreach ($rows as $row) {
            $metadata = json_decode(is_string($row['metadata']) ? $row['metadata'] : '', true);
            if (is_array($metadata) && ($metadata['type'] ?? null) === $metadataType && is_string($row['id']) && is_string($row['source_url'])) {
                $urls[$row['id']] = $row['source_url'];
            }
        }

        return $urls;
    }

    public function deleteBySourceUrl(string $sourceUrl): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM ai_documents WHERE source_url = ?',
            [$sourceUrl],
        );
    }

    /**
     * Delete documents by id; chunks and embeddings go with them (ON DELETE CASCADE).
     *
     * @param array<string> $ids
     */
    public function deleteByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM ai_documents WHERE id IN (?)',
            [array_values($ids)],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * Get all documents ordered by last update
     *
     * @return array<AiDocument>
     */
    public function findAllOrderedByUpdate(): array
    {
        return $this->createQueryBuilder('d')
            ->orderBy('d.updatedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
