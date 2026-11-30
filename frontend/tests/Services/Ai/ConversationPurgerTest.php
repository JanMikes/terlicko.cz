<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Terlicko\Web\Services\Ai\ConversationPurger;

final class ConversationPurgerTest extends KernelTestCase
{
    // Far in the past, so conversations created by fixtures/other tests never match
    private const string CUTOFF = '2001-06-01 12:00:00';

    public function testDeletesOnlyConversationsWhoseLastActivityIsBeforeTheCutoff(): void
    {
        [$connection, $purger] = $this->services();
        $ids = $this->insertScenario($connection);

        $result = $purger->purge(new \DateTimeImmutable(self::CUTOFF), batchSize: 2);

        self::assertSame(3, $result->conversations);
        self::assertSame(5, $result->messages);
        self::assertSame(1, $result->feedback);
        self::assertSame(1, $result->offtopicViolations);

        self::assertSame([], $this->existing($connection, 'ai_conversations', [$ids['old'], $ids['justBefore'], $ids['noMessages']]));
        self::assertEqualsCanonicalizing(
            [$ids['atCutoff'], $ids['endedAfter'], $ids['feedbackAfter'], $ids['recentMessage']],
            $this->existing($connection, 'ai_conversations', [$ids['atCutoff'], $ids['endedAfter'], $ids['feedbackAfter'], $ids['recentMessage']]),
        );
        // Cascade: no orphan messages/feedback of the deleted conversations
        self::assertSame(0, $this->countRows($connection, 'SELECT COUNT(*) FROM ai_messages WHERE conversation_id IN (?, ?, ?)', [$ids['old'], $ids['justBefore'], $ids['noMessages']]));
        self::assertSame(1, $this->countRows($connection, 'SELECT COUNT(*) FROM ai_message_feedback WHERE feedback_text = ?', ['kept feedback']));
        self::assertSame(0, $this->countRows($connection, 'SELECT COUNT(*) FROM ai_message_feedback WHERE feedback_text = ?', ['old feedback']));
        self::assertSame(1, $this->countRows($connection, "SELECT COUNT(*) FROM ai_offtopic_violations WHERE question LIKE 'purge-test%'"));
    }

    public function testCountMatchesPurgeAndDeletesNothing(): void
    {
        [$connection, $purger] = $this->services();
        $this->insertScenario($connection);
        $before = $this->countRows($connection, 'SELECT COUNT(*) FROM ai_conversations');

        $result = $purger->count(new \DateTimeImmutable(self::CUTOFF));

        self::assertSame(3, $result->conversations);
        self::assertSame(5, $result->messages);
        self::assertSame(1, $result->feedback);
        self::assertSame(1, $result->offtopicViolations);
        self::assertSame($before, $this->countRows($connection, 'SELECT COUNT(*) FROM ai_conversations'));
    }

    /**
     * @return array<string, string>
     */
    private function insertScenario(Connection $connection): array
    {
        $old = '2000-01-01 10:00:00';
        $ids = [];

        // Everything 1.5 years before the cutoff -> deleted (2 messages, 1 feedback)
        $ids['old'] = $this->conversation($connection, $old, '2000-01-01 10:30:00');
        $message = $this->message($connection, $ids['old'], '2000-01-01 10:01:00');
        $this->message($connection, $ids['old'], '2000-01-01 10:02:00');
        $this->feedback($connection, $message, '2000-01-01 10:03:00', 'old feedback');

        // Last message one second before the cutoff -> deleted (3 messages)
        $ids['justBefore'] = $this->conversation($connection, $old, null);
        $this->message($connection, $ids['justBefore'], $old);
        $this->message($connection, $ids['justBefore'], '2001-01-01 00:00:00');
        $this->message($connection, $ids['justBefore'], '2001-06-01 11:59:59');

        // Started and never written to -> deleted
        $ids['noMessages'] = $this->conversation($connection, $old, null);

        // Last message EXACTLY at the cutoff -> kept
        $ids['atCutoff'] = $this->conversation($connection, $old, null);
        $this->message($connection, $ids['atCutoff'], self::CUTOFF);

        // Ended after the cutoff -> kept
        $ids['endedAfter'] = $this->conversation($connection, $old, '2001-06-02 00:00:00');
        $this->message($connection, $ids['endedAfter'], $old);

        // Feedback given after the cutoff -> kept
        $ids['feedbackAfter'] = $this->conversation($connection, $old, null);
        $this->feedback($connection, $this->message($connection, $ids['feedbackAfter'], $old), '2001-07-01 00:00:00', 'kept feedback');

        // A message after the cutoff -> kept
        $ids['recentMessage'] = $this->conversation($connection, $old, null);
        $this->message($connection, $ids['recentMessage'], $old);
        $this->message($connection, $ids['recentMessage'], '2002-01-01 00:00:00');

        $this->violation($connection, '2001-06-01 11:59:59');
        $this->violation($connection, self::CUTOFF);

        return $ids;
    }

    private function conversation(Connection $connection, string $startedAt, ?string $endedAt): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO ai_conversations (id, guest_id, ip_address, started_at, ended_at, moderation_strikes) VALUES (?, ?, NULL, ?, ?, 0)',
            [$id, Uuid::uuid4()->toString(), $startedAt, $endedAt],
        );

        return $id;
    }

    private function message(Connection $connection, string $conversationId, string $createdAt): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO ai_messages (id, conversation_id, role, content, created_at) VALUES (?, ?, 'user', 'Synthetic test message', ?)",
            [$id, $conversationId, $createdAt],
        );

        return $id;
    }

    private function feedback(Connection $connection, string $messageId, string $createdAt, string $text): void
    {
        $connection->executeStatement(
            'INSERT INTO ai_message_feedback (id, message_id, feedback_text, created_at) VALUES (?, ?, ?, ?)',
            [Uuid::uuid7()->toString(), $messageId, $text, $createdAt],
        );
    }

    private function violation(Connection $connection, string $createdAt): void
    {
        $connection->executeStatement(
            'INSERT INTO ai_offtopic_violations (id, guest_id, question, created_at) VALUES (?, ?, ?, ?)',
            [Uuid::uuid7()->toString(), Uuid::uuid4()->toString(), 'purge-test ' . $createdAt, $createdAt],
        );
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function existing(Connection $connection, string $table, array $ids): array
    {
        /** @var list<string> */
        return $connection->fetchFirstColumn(
            "SELECT id::text FROM $table WHERE id::text IN (?)",
            [$ids],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $params
     */
    private function countRows(Connection $connection, string $sql, array $params = []): int
    {
        $value = $connection->fetchOne($sql, $params);
        \assert(is_numeric($value));

        return (int) $value;
    }

    /**
     * @return array{Connection, ConversationPurger}
     */
    private function services(): array
    {
        $container = self::getContainer();
        return [$container->get(Connection::class), $container->get(ConversationPurger::class)];
    }
}
