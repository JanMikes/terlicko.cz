<?php

declare(strict_types=1);

namespace Terlicko\Web\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Terlicko\Web\Entity\AiEmbedding;

/**
 * @extends ServiceEntityRepository<AiEmbedding>
 */
final class AiEmbeddingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiEmbedding::class);
    }

    /**
     * Find similar chunks using vector similarity search
     *
     * @param array<float> $queryVector
     * @param int $limit
     * @return array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, distance: float}>
     */
    public function findSimilarChunks(array $queryVector, int $limit = 10): array
    {
        $vectorString = '[' . implode(',', $queryVector) . ']';

        $sql = <<<SQL
            SELECT
                c.id as chunk_id,
                d.id as document_id,
                c.content,
                d.source_url,
                d.title,
                d.type as document_type,
                c.metadata as chunk_metadata,
                (e.vector <=> :query_vector::vector) as distance
            FROM ai_embeddings e
            INNER JOIN ai_chunks c ON c.id = e.chunk_id
            INNER JOIN ai_documents d ON d.id = c.document_id
            ORDER BY e.vector <=> :query_vector::vector
            LIMIT :limit
        SQL;

        $conn = $this->getEntityManager()->getConnection();
        $result = $conn->executeQuery($sql, [
            'query_vector' => $vectorString,
            'limit' => $limit,
        ]);

        /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, distance: float}> */
        return $result->fetchAllAssociative();
    }

    /**
     * Find similar chunks with hybrid search (vector + keyword)
     *
     * Keyword matching uses Postgres full-text search over unaccented text ('simple' config,
     * no language stemming): every keyword is a crude Czech stem matched as a word prefix
     * ("odpad:*" matches "odpady", "odpadů"), and queries typed without diacritics still match.
     * Keyword hits are ranked by the number of matched terms, then by ts_rank.
     *
     * Keyword-only hits (outside the vector top 100) still carry their real vector distance.
     *
     * @param array<float> $queryVector
     * @return array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null, distance: float, keyword_rank: float, combined_score: float}>
     */
    public function findSimilarChunksHybrid(array $queryVector, string $keywords, int $limit = 10): array
    {
        $vectorString = '[' . implode(',', $queryVector) . ']';
        $conn = $this->getEntityManager()->getConnection();

        $terms = self::buildTsQueryTerms(self::extractKeywordPatterns($keywords));

        // No significant keywords: vector-only search
        if ($terms === []) {
            $sql = <<<SQL
                SELECT
                    c.id as chunk_id,
                    d.id as document_id,
                    c.content,
                    d.source_url,
                    d.title,
                    d.type as document_type,
                    d.metadata,
                    c.metadata as chunk_metadata,
                    (e.vector <=> :query_vector::vector) as distance,
                    0::float as keyword_rank,
                    0::float as combined_score
                FROM ai_embeddings e
                INNER JOIN ai_chunks c ON c.id = e.chunk_id
                INNER JOIN ai_documents d ON d.id = c.document_id
                ORDER BY e.vector <=> :query_vector::vector, c.id
                LIMIT :limit
            SQL;

            /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null, distance: float, keyword_rank: float, combined_score: float}> */
            return $conn->executeQuery($sql, [
                'query_vector' => $vectorString,
                'limit' => $limit,
            ])->fetchAllAssociative();
        }

        $termParams = [];
        $matchCountParts = [];
        foreach ($terms as $index => $term) {
            $termParams["term_{$index}"] = $term;
            $matchCountParts[] = "(kw.tsv @@ to_tsquery('simple', unaccent(:term_{$index})))::int";
        }
        $matchCountExpr = implode(' + ', $matchCountParts);

        $sql = <<<SQL
            WITH vector_search AS (
                SELECT
                    c.id as chunk_id,
                    (e.vector <=> :query_vector::vector) as distance,
                    ROW_NUMBER() OVER (ORDER BY e.vector <=> :query_vector::vector, c.id) as rank
                FROM ai_embeddings e
                INNER JOIN ai_chunks c ON c.id = e.chunk_id
                ORDER BY rank
                LIMIT 100
            ),
            keyword_matches AS (
                SELECT
                    c.id as chunk_id,
                    ({$matchCountExpr}) as matched_terms,
                    ts_rank(kw.tsv, kw.query) as text_rank
                FROM ai_chunks c
                CROSS JOIN LATERAL (
                    SELECT
                        to_tsvector('simple', unaccent(c.content)) as tsv,
                        to_tsquery('simple', unaccent(:ts_query)) as query
                ) kw
                WHERE kw.tsv @@ kw.query
            ),
            keyword_search AS (
                SELECT
                    chunk_id,
                    matched_terms::float as keyword_rank,
                    ROW_NUMBER() OVER (ORDER BY matched_terms DESC, text_rank DESC, chunk_id) as rank
                FROM keyword_matches
                ORDER BY rank
                LIMIT 100
            )
            SELECT
                c.id as chunk_id,
                d.id as document_id,
                c.content,
                d.source_url,
                d.title,
                d.type as document_type,
                d.metadata,
                c.metadata as chunk_metadata,
                COALESCE(vs.distance, (e.vector <=> :query_vector::vector), 999) as distance,
                COALESCE(ks.keyword_rank, 0) as keyword_rank,
                -- Weighted rank fusion: 55% semantic (vector), 35% keyword
                (0.55 * COALESCE(1.0 / (vs.rank + 10), 0) + 0.35 * COALESCE(1.0 / (ks.rank + 10), 0)) as combined_score
            FROM vector_search vs
            FULL OUTER JOIN keyword_search ks ON vs.chunk_id = ks.chunk_id
            INNER JOIN ai_chunks c ON c.id = COALESCE(vs.chunk_id, ks.chunk_id)
            INNER JOIN ai_documents d ON d.id = c.document_id
            LEFT JOIN ai_embeddings e ON e.chunk_id = c.id
            ORDER BY combined_score DESC, c.id
            LIMIT :limit
        SQL;

        $params = array_merge(
            ['query_vector' => $vectorString, 'limit' => $limit, 'ts_query' => implode(' | ', $terms)],
            $termParams
        );

        /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null, distance: float, keyword_rank: float, combined_score: float}> */
        return $conn->executeQuery($sql, $params)->fetchAllAssociative();
    }

    /**
     * Turn keyword patterns into tsquery terms: stems of 4+ chars match as a word prefix,
     * shorter terms ("tj", "sk", "les") must match a whole word.
     * Patterns contain only letters and digits, so they are safe tsquery operands.
     *
     * @param array<int, string> $patterns
     * @return list<string>
     */
    public static function buildTsQueryTerms(array $patterns): array
    {
        $terms = [];
        foreach ($patterns as $pattern) {
            $terms[] = mb_strlen($pattern) >= 4 ? $pattern . ':*' : $pattern;
        }

        return array_values(array_unique($terms));
    }

    /**
     * Extract significant keywords from the query, one (stemmed) pattern per word.
     *
     * The municipality name is skipped: the normalizer and query expansion append it to
     * almost every query, and it appears in almost every document.
     *
     * @return array<int, string>
     */
    public static function extractKeywordPatterns(string $query): array
    {
        // Remove punctuation and split into words
        $cleanQuery = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        if ($cleanQuery === null) {
            return [];
        }

        $words = preg_split('/\s+/', mb_strtolower($cleanQuery), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return [];
        }

        // Important domain-specific terms that should always be included (even if short)
        $alwaysInclude = [
            // Sports
            'sport', 'tj', 'sk', 'fc', 'hc', 'fotbal', 'hokej', 'tenis', 'golf', 'volejbal', 'házená',
            // Places
            'hala', 'bazén', 'hřiště', 'stadion', 'les', 'park', 'přehrada',
            // Services
            'škola', 'školka', 'lékař', 'pošta', 'banka', 'obchod', 'knihovna',
            // Administration
            'úřad', 'starosta', 'rada', 'odbor', 'matrika',
            // Events
            'akce', 'ples', 'koncert', 'trhy', 'festival',
            // Utilities
            'voda', 'plyn', 'elektřina', 'odpad', 'svoz',
            // Municipality info - NEW
            'rozloha', 'velikost', 'počet', 'obyvatel', 'historie', 'dějiny',
            'znak', 'erb', 'vlajka', 'symboly', 'mapa', 'poloha', 'kontakt',
        ];

        // Comprehensive Czech stop words list
        $stopWords = [
            // Single-letter prepositions and conjunctions
            'a', 'i', 'k', 'o', 's', 'u', 'v', 'z',
            // Two-letter prepositions and common words
            'do', 'ke', 'ku', 'na', 'od', 'po', 've', 'za', 'ze', 'se', 'si', 'by', 'to', 'co', 'je', 'že', 'ta', 'tu', 'ty',
            // Three-letter words
            'ale', 'ani', 'asi', 'jak', 'kde', 'kdy', 'kdo', 'než', 'pod', 'pro', 'tak', 'ten', 'při', 'být', 'mít', 'jen', 'již', 'pak', 'dne',
            // Common function words
            'nebo', 'jako', 'jeho', 'její', 'jsem', 'jste', 'jsme', 'jsou', 'mám', 'máte', 'máme', 'mezi', 'před', 'toto', 'tato', 'tyto', 'této', 'tohoto', 'těchto',
            // Question words
            'jaké', 'jaká', 'jaký', 'jakou', 'jakým', 'které', 'která', 'který', 'kterou', 'kterým',
            'kolik', 'kolikrát',
            // Other common words
            'tedy', 'však', 'což', 'přece', 'sice', 'zda', 'neboť', 'protože', 'pokud', 'kdyby', 'když', 'jestli',
            // Municipality-specific (too common in this context)
            'obci', 'obce', 'obecní', 'obec',
            // Common verbs
            'má', 'mají', 'jsou', 'bylo', 'bude',
        ];

        $patterns = [];
        foreach ($words as $word) {
            // Skip stop words
            if (in_array($word, $stopWords, true)) {
                continue;
            }

            // Skip the municipality name in any form (Těrlicko, Těrlicku, těrlický, terlicko, ...)
            if (str_starts_with($word, 'těrlick') || str_starts_with($word, 'terlick')) {
                continue;
            }

            // Include if it's a domain term
            if (in_array($word, $alwaysInclude, true)) {
                $patterns[] = $word;
                continue;
            }

            // Include if it's long enough; the stem alone covers the word (prefix match)
            if (mb_strlen($word) >= 3) {
                $patterns[] = self::stemCzechWord($word);
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Apply aggressive Czech stemming to improve word matching
     * Strips common Czech suffixes while keeping minimum 4 chars
     */
    private static function stemCzechWord(string $word): string
    {
        // Aggressive Czech noun/adjective suffixes - ordered by length (longest first)
        $suffixes = [
            // Long compound suffixes
            'ových', 'ovými', 'ovou', 'ového', 'ovému',
            'ními', 'ního', 'nímu', 'ním',
            'ová', 'ový', 'ové', 'ovým',
            // Case endings
            'ách', 'ami', 'ech', 'ům', 'ím',
            'ou', 'em', 'ů', 'ích',
            // Short endings
            'y', 'u', 'e', 'i', 'a',
        ];

        foreach ($suffixes as $suffix) {
            // Keep at least 4 chars after stripping
            if (mb_strlen($word) > mb_strlen($suffix) + 3 &&
                str_ends_with($word, $suffix)) {
                return mb_substr($word, 0, -mb_strlen($suffix));
            }
        }

        return $word;
    }

    /**
     * Find similar chunks from webpages only (for fallback search)
     *
     * @param array<float> $queryVector
     * @param int $limit
     * @return array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null, distance: float}>
     */
    public function findSimilarChunksWebpageOnly(array $queryVector, int $limit = 5): array
    {
        $vectorString = '[' . implode(',', $queryVector) . ']';

        $sql = <<<SQL
            SELECT
                c.id as chunk_id,
                d.id as document_id,
                c.content,
                d.source_url,
                d.title,
                d.type as document_type,
                d.metadata,
                c.metadata as chunk_metadata,
                (e.vector <=> :query_vector::vector) as distance,
                0::float as keyword_rank,
                0::float as combined_score
            FROM ai_embeddings e
            INNER JOIN ai_chunks c ON c.id = e.chunk_id
            INNER JOIN ai_documents d ON d.id = c.document_id
            WHERE d.type = 'webpage'
            ORDER BY e.vector <=> :query_vector::vector
            LIMIT :limit
        SQL;

        $conn = $this->getEntityManager()->getConnection();
        $result = $conn->executeQuery($sql, [
            'query_vector' => $vectorString,
            'limit' => $limit,
        ]);

        /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null, distance: float}> */
        return $result->fetchAllAssociative();
    }

    /**
     * Create vector index for faster similarity searches
     */
    public function createVectorIndex(): void
    {
        $sql = <<<SQL
            CREATE INDEX IF NOT EXISTS ai_embeddings_vector_idx
            ON ai_embeddings
            USING ivfflat (vector vector_cosine_ops)
            WITH (lists = 100)
        SQL;

        $this->getEntityManager()->getConnection()->executeStatement($sql);
    }
}
