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
     * @param array<string, string> $toDelete document id => source URL
     */
    private function __construct(
        public array $toDelete,
        public int $totalDocuments,
        public bool $blocked,
    ) {}

    /**
     * @param array<string, string> $existing document id => source URL
     * @param array<string, true> $seenUrls source URLs seen in the run
     */
    public static function create(array $existing, array $seenUrls, bool $force = false): self
    {
        $toDelete = array_filter($existing, static fn (string $url): bool => !isset($seenUrls[$url]));
        $total = count($existing);

        $blocked = !$force && $toDelete !== [] && (
            $seenUrls === []
            || count($toDelete) > $total * self::MAX_RATIO
        );

        return new self($toDelete, $total, $blocked);
    }
}
