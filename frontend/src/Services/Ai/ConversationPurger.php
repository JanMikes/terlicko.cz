<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Terlicko\Web\Value\Ai\ConversationPurgeResult;

/**
 * Retention of the AI chat: deletes conversations whose LAST ACTIVITY is older than a cutoff.
 *
 * Last activity = the latest of started_at, ended_at, the newest message and the newest
 * feedback on one of its messages. Rows exactly at the cutoff are kept (strict <).
 * Messages and feedback go with their conversation through the database cascades
 * (ai_messages.conversation_id and ai_message_feedback.message_id are ON DELETE CASCADE).
 * Off-topic violations are not linked to a conversation (only to the guest id), so they are
 * purged by their own created_at.
 */
final class ConversationPurger
{
    private const string EXPIRED_CONVERSATIONS = <<<'SQL'
        FROM ai_conversations c
        WHERE c.started_at < :cutoff
          AND GREATEST(
                c.started_at,
                c.ended_at,
                (SELECT MAX(m.created_at) FROM ai_messages m WHERE m.conversation_id = c.id),
                (SELECT MAX(f.created_at) FROM ai_message_feedback f JOIN ai_messages m ON m.id = f.message_id WHERE m.conversation_id = c.id)
              ) < :cutoff
        SQL;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function count(\DateTimeImmutable $cutoff): ConversationPurgeResult
    {
        $params = ['cutoff' => $cutoff];
        $types = ['cutoff' => Types::DATETIME_IMMUTABLE];

        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS conversations,
                    COALESCE(SUM((SELECT COUNT(*) FROM ai_messages m WHERE m.conversation_id = c.id)), 0) AS messages,
                    COALESCE(SUM((SELECT COUNT(*) FROM ai_message_feedback f JOIN ai_messages m ON m.id = f.message_id WHERE m.conversation_id = c.id)), 0) AS feedback
             ' . self::EXPIRED_CONVERSATIONS,
            $params,
            $types,
        );
        \assert($row !== false);

        $violations = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ai_offtopic_violations WHERE created_at < :cutoff',
            $params,
            $types,
        );

        return new ConversationPurgeResult(
            conversations: self::int($row['conversations']),
            messages: self::int($row['messages']),
            feedback: self::int($row['feedback']),
            offtopicViolations: self::int($violations),
        );
    }

    /**
     * Deletes in batches, each batch in its own transaction, so a large first run never
     * holds long locks on the live chat tables.
     */
    public function purge(\DateTimeImmutable $cutoff, int $batchSize = 500): ConversationPurgeResult
    {
        $params = ['cutoff' => $cutoff, 'limit' => $batchSize];
        $types = ['cutoff' => Types::DATETIME_IMMUTABLE, 'limit' => Types::INTEGER];
        $result = new ConversationPurgeResult(0, 0, 0, 0);

        while (true) {
            /** @var list<string> $ids */
            $ids = $this->connection->fetchFirstColumn('SELECT c.id ' . self::EXPIRED_CONVERSATIONS . ' ORDER BY c.started_at LIMIT :limit', $params, $types);
            if ($ids === []) {
                break;
            }

            $batch = $this->connection->transactional(function (Connection $connection) use ($ids): ConversationPurgeResult {
                $idParams = ['ids' => $ids];
                $idTypes = ['ids' => ArrayParameterType::STRING];

                $messages = $connection->fetchOne('SELECT COUNT(*) FROM ai_messages WHERE conversation_id IN (:ids)', $idParams, $idTypes);
                $feedback = $connection->fetchOne(
                    'SELECT COUNT(*) FROM ai_message_feedback f JOIN ai_messages m ON m.id = f.message_id WHERE m.conversation_id IN (:ids)',
                    $idParams,
                    $idTypes,
                );
                // Messages + feedback follow via ON DELETE CASCADE
                $conversations = $connection->executeStatement('DELETE FROM ai_conversations WHERE id IN (:ids)', $idParams, $idTypes);

                return new ConversationPurgeResult(self::int($conversations), self::int($messages), self::int($feedback), 0);
            });

            $result = $result->add($batch);
        }

        do {
            $deleted = self::int($this->connection->executeStatement(
                'DELETE FROM ai_offtopic_violations WHERE id IN (SELECT id FROM ai_offtopic_violations WHERE created_at < :cutoff LIMIT :limit)',
                $params,
                $types,
            ));
            $result = $result->add(new ConversationPurgeResult(0, 0, 0, $deleted));
        } while ($deleted > 0);

        return $result;
    }

    private static function int(mixed $value): int
    {
        \assert(is_numeric($value));

        return (int) $value;
    }
}
