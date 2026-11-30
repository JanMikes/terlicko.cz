<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

/**
 * Decides which indexed documents to delete after a full ingest run:
 * those whose source URL was not seen in the run. Refuses (blocked) when that would
 * delete more than MAX_RATIO of all documents - a sign of a broken run, not real deletions.
 */
readonly final class PrunePlan
{
    public const float MAX_RATIO = 0.3;

    /**
     * Per document type (pdf/image/webpage): a source that suddenly returns nothing or a
     * truncated page (lost API permission, pagination cap) must not wipe that type, even
     * when it is well under MAX_RATIO of all documents.
     */
    public const float MAX_TYPE_RATIO = 0.6;
    private const int MIN_TYPE_SIZE = 5;

    /**
     * Curated FAQ answers are exempt from the per-type ratio: several entries legitimately
     * expire (Platnost do) or get unpublished on the same day, and a FAQ that Strapi refuses
     * to serve (403/404) is kept by the ingest itself (AiSourceUnavailable), never pruned.
     */
    private const array TYPES_WITHOUT_RATIO_GUARD = ['faq'];

    /** Targeted (one content type) prune: this many deletions never need a ratio check. */
    public const int SCOPED_FREE_DELETES = 5;

    /**
     * @param array<string, string> $toDelete document id => source URL
     */
    private function __construct(
        public array $toDelete,
        public int $totalDocuments,
        public bool $blocked,
        public ?string $blockReason = null,
    ) {}

    /**
     * @param array<string, string> $existing document id => source URL
     * @param array<string, true> $seenUrls source URLs seen in the run
     * @param array<string, string> $types document id => type (pdf, image, webpage)
     */
    public static function create(array $existing, array $seenUrls, bool $force = false, array $types = []): self
    {
        $toDelete = array_filter($existing, static fn (string $url): bool => !isset($seenUrls[$url]));
        $total = count($existing);

        if ($force || $toDelete === []) {
            return new self($toDelete, $total, false);
        }

        if ($seenUrls === []) {
            return new self($toDelete, $total, true, 'nothing was seen in this run');
        }

        if (count($toDelete) > $total * self::MAX_RATIO) {
            return new self($toDelete, $total, true, sprintf('%d of %d documents (limit %d%%)', count($toDelete), $total, (int) (self::MAX_RATIO * 100)));
        }

        $perType = array_count_values(array_intersect_key($types, $existing));
        $deletedPerType = array_count_values(array_intersect_key($types, $toDelete));
        foreach ($deletedPerType as $type => $deleted) {
            if (in_array($type, self::TYPES_WITHOUT_RATIO_GUARD, true)) {
                continue;
            }

            $typeTotal = $perType[$type] ?? 0;
            if ($typeTotal >= self::MIN_TYPE_SIZE && $deleted > $typeTotal * self::MAX_TYPE_RATIO) {
                return new self($toDelete, $total, true, sprintf('%d of %d "%s" documents (limit %d%% per type)', $deleted, $typeTotal, $type, (int) (self::MAX_TYPE_RATIO * 100)));
            }
        }

        return new self($toDelete, $total, false);
    }

    /**
     * Prune of ONE content type after re-extracting only that type (instant re-index).
     * A handful of deletions (one unpublished entry, a few expired notices) always goes
     * through; a mass deletion of a guarded type (empty or truncated Strapi answer) is blocked
     * and left to the nightly run, which has its own guard and alerts.
     *
     * @param array<string, string> $existing document id => source URL, documents of that type only
     * @param array<string, true> $seenUrls
     */
    public static function createScoped(array $existing, array $seenUrls, bool $guarded = true): self
    {
        $toDelete = array_filter($existing, static fn (string $url): bool => !isset($seenUrls[$url]));
        $total = count($existing);
        $deleted = count($toDelete);

        if ($guarded && $deleted > self::SCOPED_FREE_DELETES && $deleted > $total * self::MAX_RATIO) {
            return new self($toDelete, $total, true, sprintf('%d of %d documents of this type (limit %d%% when more than %d)', $deleted, $total, (int) (self::MAX_RATIO * 100), self::SCOPED_FREE_DELETES));
        }

        return new self($toDelete, $total, false);
    }
}
