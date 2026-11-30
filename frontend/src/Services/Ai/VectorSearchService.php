<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Terlicko\Web\Repository\AiEmbeddingRepository;

readonly final class VectorSearchService
{
    /**
     * Multipliers of the fused (RRF) score per document type. RRF scores are flat (rank 1 vs
     * rank 10 is only ~1.15x), so these are modest: 1.1 lifts a web page ~6 ranks over PDF
     * attachments; a curated FAQ answer gets a bit more - it wins near-ties, but a FAQ ranked
     * far down never jumps over the clearly best hit.
     */
    public const array TYPE_BOOST = [
        'webpage' => 1.1,
        'faq' => 1.15,
    ];

    /** Official content (web pages, curated FAQ answers) guaranteed a place in the top results */
    private const array OFFICIAL_TYPES = ['webpage', 'faq'];

    /**
     * Czech question words to strip from queries before embedding generation
     * These words don't add semantic meaning and dilute the embedding quality
     *
     * @var array<string>
     */
    private const CZECH_QUESTION_WORDS = [
        // Question pronouns - jaký
        'jaký', 'jaká', 'jaké', 'jakou', 'jakým', 'jakých', 'jakými', 'jakého', 'jakému',
        // Question pronouns - který
        'který', 'která', 'které', 'kterou', 'kterým', 'kterých', 'kterými', 'kterého', 'kterému',
        // Quantity
        'kolik', 'kolikrát', 'kolikátý', 'kolikátá',
        // Place/direction
        'kdy', 'kde', 'kam', 'odkud', 'kudy', 'odkdy', 'dokdy',
        // Manner/reason
        'jak', 'proč', 'nač', 'zač', 'začo',
        // What
        'co', 'čeho', 'čemu', 'čím', 'čem',
        // Who
        'kdo', 'koho', 'komu', 'kým', 'kom',
        // Whose
        'čí', 'čího', 'čímu', 'čím', 'číž',
    ];

    /**
     * Common Czech verbs that don't add meaning to search queries
     *
     * @var array<string>
     */
    private const MEANINGLESS_VERBS = [
        // To be
        'je', 'jsou', 'jsem', 'jste', 'jsme', 'byl', 'byla', 'bylo', 'byli', 'byly', 'bude', 'budou',
        // To have
        'má', 'mají', 'máte', 'máme', 'mám', 'měl', 'měla', 'měli', 'mělo',
        // Finding/searching
        'najdu', 'najít', 'hledat', 'hledám', 'zjistit', 'zjistím', 'dozvědět', 'dozvím',
        // Can/may
        'můžu', 'mohu', 'můžete', 'můžeme', 'lze', 'dá', 'dají',
        // Commands
        'řekni', 'pověz', 'ukaž', 'poraď', 'napiš', 'vysvětli',
        // Misc
        'chci', 'chceme', 'potřebuji', 'potřebujeme', 'chtěl', 'chtěla',
    ];

    /**
     * Common topic expansions for short queries to improve search relevance
     * Maps common query terms to expanded search phrases
     *
     * @var array<string, string>
     */
    private const QUERY_EXPANSIONS = [
        // Sports
        'sport' => 'sport sportovní aktivity kluby tělovýchova',
        'fotbal' => 'fotbal fotbalový klub TJ hřiště',
        'hokej' => 'hokej hokejový klub zimní stadion',
        // Culture & Education
        'kultura' => 'kultura kulturní akce události divadlo koncert',
        'škola' => 'škola základní mateřská vzdělávání',
        // Administration
        'úřad' => 'obecní úřad úřední hodiny kontakt',
        'starosta' => 'starosta vedení obce zastupitelstvo',
        'kontakt' => 'kontakt telefon email adresa úřad',
        'poplatky' => 'poplatky platby ceny sazby místní',
        // Utilities
        'odpad' => 'odpad odpady svoz popelnice komunální',
        'voda' => 'voda vodné stočné vodovod kanalizace',
        'doprava' => 'doprava autobus MHD parkování silnice',
        // Health & Social
        'zdraví' => 'zdraví lékař ordinace zdravotnictví',
        'senioři' => 'senioři důchodci sociální služby',
        // Housing & Nature
        'bydlení' => 'bydlení byty nemovitosti stavba',
        'příroda' => 'příroda přehrada les park turistika',
        // Children
        'děti' => 'děti mládež kroužky volnočasové aktivity',
        // Municipality info - NEW
        'rozloha' => 'rozloha velikost plocha rozměr km² kilometrů čtverečních výměra',
        'počet' => 'počet obyvatel občanů lidí populace',
        'historie' => 'historie dějiny založení vznik minulost letopočet',
        'symboly' => 'symboly znak vlajka erb heraldika',
        'erb' => 'erb znak symboly heraldika',
        'znak' => 'znak erb symboly heraldika',
        'mapa' => 'mapa poloha umístění lokace zeměpisný',
        'adresa' => 'adresa sídlo úřad kontakt',
    ];

    public function __construct(
        private AiEmbeddingRepository $embeddingRepository,
        private EmbeddingService $embeddingService,
        private QueryNormalizerService $queryNormalizer,
    ) {
    }

    /**
     * Search for relevant chunks using vector similarity
     *
     * @return array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, distance: float}>
     */
    public function search(string $query, int $limit = 15): array
    {
        // Normalize query using LLM (handles Czech declension)
        $normalizedQuery = $this->queryNormalizer->normalizeQuery($query);

        // Preprocess query to remove question words and meaningless verbs
        $preprocessedQuery = $this->preprocessQueryForEmbedding($normalizedQuery);

        // Expand query for better search
        $expandedQuery = self::expandQuery($preprocessedQuery);

        // Generate embedding for the expanded query
        $embeddingData = $this->embeddingService->generateEmbedding($expandedQuery);

        // Search for similar chunks
        return $this->embeddingRepository->findSimilarChunks(
            $embeddingData['embedding'],
            $limit
        );
    }

    /**
     * Hybrid search combining vector similarity and keyword matching
     *
     * @param float $distanceThreshold Maximum cosine distance (0-2, lower = more similar). Results above this threshold are filtered out.
     * @param int $minResults Minimum number of results to return even if above threshold (for better UX)
     * @return array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, distance: float, keyword_rank: float, combined_score: float}>
     */
    public function hybridSearch(string $query, int $limit = 15, float $distanceThreshold = 0.65, int $minResults = 5): array
    {
        // Normalize query using LLM (handles Czech declension)
        $normalizedQuery = $this->queryNormalizer->normalizeQuery($query);

        // Preprocess query to remove question words and meaningless verbs
        $preprocessedQuery = $this->preprocessQueryForEmbedding($normalizedQuery);

        // Expand query for better search
        $expandedQuery = self::expandQuery($preprocessedQuery);

        // Generate embedding for the expanded query
        $embeddingData = $this->embeddingService->generateEmbedding($expandedQuery);

        // Perform hybrid search (pass preprocessed query for keyword matching, not original)
        $results = $this->embeddingRepository->findSimilarChunksHybrid(
            $embeddingData['embedding'],
            $preprocessedQuery, // Use preprocessed for keywords
            $limit
        );

        /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, distance: float, keyword_rank: float, combined_score: float}> */
        return self::applyThresholdAndLimit($results, $distanceThreshold, $minResults, $limit);
    }

    /**
     * Retrieval for a chat message: the single entry point for the chat controller and ai:eval.
     *
     * Follow-ups ("a kdy?") are first rewritten into a standalone question from the prior
     * conversation; that question then feeds both search pipelines.
     *
     * @param array<array{role: string, content: string}> $history prior messages, WITHOUT the current one
     * @return array{search_query: string, results: array<array<string, mixed>>}
     */
    public function searchForChat(string $message, array $history, int $limit = 20): array
    {
        $searchQuery = $this->queryNormalizer->rewriteWithHistory($message, $history);

        return [
            'search_query' => $searchQuery,
            'results' => $this->dualQueryHybridSearch($searchQuery, $limit),
        ];
    }

    /**
     * Dual-query hybrid search combining original and LLM-normalized queries
     *
     * This method runs searches with both the original query and the LLM-normalized query,
     * then merges results using Reciprocal Rank Fusion (RRF). This preserves the benefits
     * of normalization (Czech grammar handling, synonyms) while maintaining precision
     * of the original query.
     *
     * Results are ordered by the fused score. The distance threshold only drops vector-only
     * hits; chunks matching a keyword always stay eligible.
     *
     * @param float $distanceThreshold Maximum cosine distance (0-2, lower = more similar) for hits without a keyword match
     * @param int $minResults Minimum number of results to return even if above threshold
     * @return array<array<string, mixed>>
     */
    public function dualQueryHybridSearch(
        string $query,
        int $limit = 20,
        float $distanceThreshold = 0.65,
        int $minResults = 5
    ): array {
        // 1. Search with ORIGINAL query (preprocessed but NOT LLM-normalized)
        $preprocessedOriginal = $this->preprocessQueryForEmbedding($query);
        $expandedOriginal = self::expandQuery($preprocessedOriginal);
        $embeddingOriginal = $this->embeddingService->generateEmbedding($expandedOriginal);

        // 2. Search with NORMALIZED query (LLM-normalized)
        $normalizedQuery = $this->queryNormalizer->normalizeQuery($query);
        $preprocessedNormalized = $this->preprocessQueryForEmbedding($normalizedQuery);
        $expandedNormalized = self::expandQuery($preprocessedNormalized);
        $embeddingNormalized = $this->embeddingService->generateEmbedding($expandedNormalized);

        // 3. Get results from both pipelines (get more to ensure overlap)
        $resultsOriginal = $this->embeddingRepository->findSimilarChunksHybrid(
            $embeddingOriginal['embedding'],
            $preprocessedOriginal,
            $limit * 2
        );

        $resultsNormalized = $this->embeddingRepository->findSimilarChunksHybrid(
            $embeddingNormalized['embedding'],
            $preprocessedNormalized,
            $limit * 2
        );

        // 4. Merge with RRF
        $merged = self::mergeWithRRF($resultsOriginal, $resultsNormalized);

        // 5. Check for webpage (or FAQ answer) presence and apply fallback if needed
        $hasWebpage = false;
        foreach (array_slice($merged, 0, 5) as $result) {
            if (in_array($result['document_type'] ?? '', self::OFFICIAL_TYPES, true)) {
                $hasWebpage = true;
                break;
            }
        }

        // If no webpages in top 5, explicitly search webpages and inject if relevant
        if (!$hasWebpage) {
            $webpageResults = $this->embeddingRepository->findSimilarChunksWebpageOnly(
                $embeddingOriginal['embedding'],
                5
            );

            foreach ($webpageResults as $wpResult) {
                // Only inject if distance is reasonable (0.8 = somewhat relevant)
                if ((float) $wpResult['distance'] <= 0.8) {
                    $merged = $this->injectWebpageResult($merged, $wpResult);
                }
            }
        }

        // 6. Drop re-uploads of the same poster/PDF, then apply threshold and limit
        return self::applyThresholdAndLimit(self::dropDuplicateContent($merged), $distanceThreshold, $minResults, $limit);
    }

    /**
     * The same poster or PDF is often uploaded several times (different file hash, same text).
     * Identical chunks would fill most context slots with one fact, so keep only the
     * best-ranked copy. The "Dokument:/Zveřejněno:" header differs per upload and is ignored.
     *
     * @param array<array<string, mixed>> $results ordered by fused score
     * @return list<array<string, mixed>>
     */
    public static function dropDuplicateContent(array $results): array
    {
        $seen = [];
        $unique = [];

        foreach ($results as $result) {
            $content = is_string($result['content'] ?? null) ? $result['content'] : '';
            $body = preg_replace('/^(Dokument|Zveřejněno|Platnost do|Termín):.*$/mu', '', $content) ?? $content;
            $body = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $body) ?? $body));

            if ($body !== '') {
                $key = md5($body);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $unique[] = $result;
        }

        return $unique;
    }

    /**
     * Merge two result sets using Reciprocal Rank Fusion (RRF)
     *
     * RRF is a simple and effective method for combining ranked lists.
     * Score = sum(1 / (k + rank)) where k is a constant (typically 60)
     *
     * @param array<array<string, mixed>> $results1
     * @param array<array<string, mixed>> $results2
     * @return array<array<string, mixed>>
     */
    public static function mergeWithRRF(array $results1, array $results2, float $k = 60): array
    {
        /** @var array<string, float> $scores */
        $scores = [];
        /** @var array<string, array<string, mixed>> $dataByChunk */
        $dataByChunk = [];

        // Score from first result set
        foreach ($results1 as $rank => $result) {
            /** @var string $chunkId */
            $chunkId = $result['chunk_id'];
            $scores[$chunkId] = ($scores[$chunkId] ?? 0) + (1 / ($k + $rank + 1));
            $dataByChunk[$chunkId] = $result;
        }

        // Score from second result set
        foreach ($results2 as $rank => $result) {
            /** @var string $chunkId */
            $chunkId = $result['chunk_id'];
            $scores[$chunkId] = ($scores[$chunkId] ?? 0) + (1 / ($k + $rank + 1));

            if (!isset($dataByChunk[$chunkId])) {
                $dataByChunk[$chunkId] = $result;
                continue;
            }

            // Seen in both pipelines: keep the better distance AND the better keyword match,
            // so a keyword hit from one pipeline is not lost
            $existing = $dataByChunk[$chunkId];
            $existing['distance'] = min(self::number($existing, 'distance', 999.0), self::number($result, 'distance', 999.0));
            $existing['keyword_rank'] = max(self::number($existing, 'keyword_rank', 0.0), self::number($result, 'keyword_rank', 0.0));
            $dataByChunk[$chunkId] = $existing;
        }

        // Small boosts: official web pages over PDF attachments, curated FAQ answers slightly more
        foreach ($scores as $chunkId => $score) {
            $type = $dataByChunk[$chunkId]['document_type'] ?? '';
            $scores[$chunkId] = $score * (is_string($type) ? (self::TYPE_BOOST[$type] ?? 1.0) : 1.0);
        }

        // Sort by RRF score (descending)
        arsort($scores);

        // Build final results
        $merged = [];
        foreach ($scores as $chunkId => $rrfScore) {
            $result = $dataByChunk[$chunkId];
            $result['rrf_score'] = $rrfScore;
            $merged[] = $result;
        }

        return $merged;
    }

    /**
     * Inject a webpage result into merged results if not already present
     *
     * @param array<array<string, mixed>> $merged
     * @param array<string, mixed> $wpResult
     * @return array<array<string, mixed>>
     */
    private function injectWebpageResult(array $merged, array $wpResult): array
    {
        /** @var string $chunkId */
        $chunkId = $wpResult['chunk_id'];

        // Check if already in results
        foreach ($merged as $result) {
            /** @var string $existingChunkId */
            $existingChunkId = $result['chunk_id'];
            if ($existingChunkId === $chunkId) {
                return $merged;
            }
        }

        // Add webpage result with a reasonable RRF score (between top results)
        $wpResult['rrf_score'] = 0.015; // Places it in top 10 typically
        $merged[] = $wpResult;

        // Re-sort by RRF score
        usort($merged, fn($a, $b) => ($b['rrf_score'] ?? 0) <=> ($a['rrf_score'] ?? 0));

        return $merged;
    }

    /**
     * Apply distance threshold and limit to results, keeping their (fused) order.
     *
     * The threshold only drops vector-only hits: a chunk with a keyword match always stays
     * eligible. If fewer than $minResults survive, the best-ranked dropped hits fill the gap.
     *
     * @param array<array<string, mixed>> $results ordered by fused score
     * @return array<array<string, mixed>>
     */
    public static function applyThresholdAndLimit(
        array $results,
        float $distanceThreshold,
        int $minResults,
        int $limit
    ): array {
        $results = array_values($results);
        $keep = [];

        foreach ($results as $index => $result) {
            $hasKeywordMatch = self::number($result, 'keyword_rank', 0.0) > 0;
            if ($hasKeywordMatch || self::number($result, 'distance', 999.0) <= $distanceThreshold) {
                $keep[$index] = true;
            }
        }

        // Ensure minimum results: top-ranked dropped hits, in their original position
        foreach ($results as $index => $result) {
            if (count($keep) >= $minResults) {
                break;
            }
            $keep[$index] = true;
        }

        $kept = array_values(array_filter($results, static fn (int $index): bool => isset($keep[$index]), ARRAY_FILTER_USE_KEY));

        return array_slice($kept, 0, $limit);
    }

    /**
     * Numeric field of a result row (Postgres may return numbers as strings).
     *
     * @param array<string, mixed> $row
     */
    private static function number(array $row, string $key, float $default): float
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * Preprocess query by removing question words and meaningless verbs
     * This improves embedding quality by focusing on semantic content
     */
    private function preprocessQueryForEmbedding(string $query): string
    {
        $words = preg_split('/\s+/', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || empty($words)) {
            return $query;
        }

        // Remove question words and meaningless verbs
        $filtered = array_filter($words, fn(string $word): bool =>
            !in_array($word, self::CZECH_QUESTION_WORDS, true) &&
            !in_array($word, self::MEANINGLESS_VERBS, true) &&
            mb_strlen($word) > 1
        );

        // If we filtered out everything, return original
        if (empty($filtered)) {
            return $query;
        }

        return implode(' ', $filtered);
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
     * Expand short or vague queries with contextual terms for better search
     *
     * Short queries like "sport" get expanded to include related terms,
     * improving both vector similarity matching and keyword search.
     * Keys match whole words (or their stems) only: "rozpočet" must not trigger "počet".
     */
    public static function expandQuery(string $query): string
    {
        $normalizedQuery = mb_strtolower(trim($query));

        // Check for exact matches in expansion map
        if (isset(self::QUERY_EXPANSIONS[$normalizedQuery])) {
            return self::QUERY_EXPANSIONS[$normalizedQuery] . ' Těrlicko';
        }

        // Check each word (and its stem) for expansion matches
        $words = preg_split('/[^\p{L}\p{N}²]+/u', $normalizedQuery, -1, PREG_SPLIT_NO_EMPTY);
        if ($words !== false) {
            foreach ($words as $word) {
                // Check exact word match
                if (isset(self::QUERY_EXPANSIONS[$word])) {
                    return $query . ' ' . self::QUERY_EXPANSIONS[$word] . ' Těrlicko';
                }
                // Check stemmed word match
                $stemmed = self::stemCzechWord($word);
                if ($stemmed !== $word && isset(self::QUERY_EXPANSIONS[$stemmed])) {
                    return $query . ' ' . self::QUERY_EXPANSIONS[$stemmed] . ' Těrlicko';
                }
            }
        }

        // For short queries (1-2 words), add Těrlicko context
        $wordCount = str_word_count($normalizedQuery);
        if ($wordCount <= 2) {
            return $query . ' Těrlicko obec';
        }

        return $query;
    }
}
