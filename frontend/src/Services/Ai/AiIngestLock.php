<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Doctrine\DBAL\Connection;

/**
 * One writer of the AI index at a time: the nightly ai:ingest and the frequent
 * ai:ingest-pending must not ingest the same document concurrently (two inserts of one
 * source URL would leave duplicates). Postgres session advisory lock: shared by all
 * containers using the database, released automatically when the process ends.
 */
final class AiIngestLock
{
    private const int LOCK_KEY = 74_221_001;

    private bool $held = false;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function tryAcquire(): bool
    {
        if (!$this->held) {
            $this->held = (bool) $this->connection->fetchOne('SELECT pg_try_advisory_lock(?)', [self::LOCK_KEY]);
        }

        return $this->held;
    }

    /**
     * Wait for the lock (the frequent run is short), giving up after $timeoutSeconds.
     */
    public function acquire(int $timeoutSeconds): bool
    {
        $deadline = time() + $timeoutSeconds;

        while (!$this->tryAcquire()) {
            if (time() >= $deadline) {
                return false;
            }
            sleep(5);
        }

        return true;
    }

    public function release(): void
    {
        if ($this->held) {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
            $this->held = false;
        }
    }
}
