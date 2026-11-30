<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;

/**
 * Queue of content changed in Strapi (table ai_reindex_requests, entity AiReindexRequest).
 * The Strapi webhook only records what changed (one cheap INSERT); ai:ingest-pending
 * re-indexes it from cron, outside the web request (PDF parsing stays in the ingest job).
 *
 * @phpstan-type ReindexRequest array{id: int, source: string, reference: string|null, event: string, attempts: int}
 */
readonly final class AiReindexQueue
{
    public const string SOURCE_MEDIA = 'media';

    /** A request failing this many runs is dropped (the nightly full ingest is the safety net). */
    public const int MAX_ATTEMPTS = 3;

    /**
     * Strapi content type UID => AI content type (AiDocumentMetadata type).
     * Menu changes move section URLs (StrapiLinkHelper), so they re-index sections.
     */
    private const array SOURCES = [
        'api::aktuality.aktuality' => 'aktualita',
        'api::uredni-deska.uredni-deska' => 'uredni_deska',
        'api::kalendar-akci.kalendar-akci' => 'kalendar_akci',
        'api::sekce.sekce' => 'sekce',
        'api::menu.menu' => 'sekce',
        'api::terka-faq.terka-faq' => AiDocumentMetadata::TYPE_FAQ,
    ];

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {}

    /**
     * What a Strapi webhook payload asks to re-index, or null when it does not feed the AI index.
     *
     * Entries: {"event": "entry.publish", "uid": "api::aktuality.aktuality", "entry": {"documentId": …}}
     * (types without draft & publish send entry.create/update/delete only).
     * Media:   {"event": "media.delete", "media": {"url": "/uploads/x.pdf", …}}
     *
     * @param array<mixed> $payload
     * @return null|array{source: string, reference: string|null, event: string}
     */
    public static function requestFromWebhook(array $payload): null|array
    {
        $event = $payload['event'] ?? null;
        if (!is_string($event)) {
            return null;
        }

        if (str_starts_with($event, 'entry.')) {
            $uid = $payload['uid'] ?? null;
            $source = is_string($uid) ? (self::SOURCES[$uid] ?? null) : null;
            if ($source === null) {
                return null;
            }

            $entry = $payload['entry'] ?? null;
            $documentId = is_array($entry) ? ($entry['documentId'] ?? null) : null;

            return ['source' => $source, 'reference' => is_string($documentId) ? $documentId : null, 'event' => $event];
        }

        if (str_starts_with($event, 'media.')) {
            $media = $payload['media'] ?? null;
            $url = is_array($media) ? ($media['url'] ?? null) : null;
            if (!is_string($url) || $url === '') {
                return null;
            }

            return ['source' => self::SOURCE_MEDIA, 'reference' => AiContentExtractor::publicUrl($url), 'event' => $event];
        }

        return null;
    }

    /**
     * Record a change; an identical request still waiting is not duplicated.
     */
    public function schedule(string $source, null|string $reference, string $event): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ai_reindex_requests (source, reference, event, requested_at, attempts)
             SELECT CAST(:source AS VARCHAR), CAST(:reference AS VARCHAR), CAST(:event AS VARCHAR), CAST(:requested_at AS TIMESTAMP), 0
             WHERE NOT EXISTS (
                 SELECT 1 FROM ai_reindex_requests
                 WHERE source = CAST(:source AS VARCHAR) AND reference IS NOT DISTINCT FROM CAST(:reference AS VARCHAR)
                   AND event = CAST(:event AS VARCHAR) AND attempts = 0
             )',
            [
                'source' => $source,
                'reference' => $reference === null ? null : mb_substr($reference, 0, 1000),
                'event' => mb_substr($event, 0, 40),
                'requested_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * @return list<ReindexRequest>
     */
    public function pending(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT id, source, reference, event, attempts FROM ai_reindex_requests ORDER BY id');

        return array_map(static fn (array $row): array => [
            'id' => is_numeric($row['id']) ? (int) $row['id'] : 0,
            'source' => is_string($row['source']) ? $row['source'] : '',
            'reference' => is_string($row['reference']) ? $row['reference'] : null,
            'event' => is_string($row['event']) ? $row['event'] : '',
            'attempts' => is_numeric($row['attempts']) ? (int) $row['attempts'] : 0,
        ], $rows);
    }

    /**
     * Requests up to $lastId are done. Newer ones (webhooks during the run) stay queued.
     */
    public function complete(int $lastId): void
    {
        $this->connection->executeStatement('DELETE FROM ai_reindex_requests WHERE id <= ?', [$lastId]);
    }

    /**
     * The run failed: retry later, but drop requests that failed MAX_ATTEMPTS times.
     *
     * @return int number of dropped requests
     */
    public function fail(int $lastId): int
    {
        $this->connection->executeStatement('UPDATE ai_reindex_requests SET attempts = attempts + 1 WHERE id <= ?', [$lastId]);

        return (int) $this->connection->executeStatement(
            'DELETE FROM ai_reindex_requests WHERE id <= ? AND attempts >= ?',
            [$lastId, self::MAX_ATTEMPTS],
        );
    }
}
