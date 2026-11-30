<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\ConsoleCommands;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AiPurgeConversationsCommandTest extends KernelTestCase
{
    public function testDryRunCountsButDeletesNothing(): void
    {
        $connection = $this->connection();
        $old = $this->conversation($connection, (new \DateTimeImmutable('-25 months'))->format('Y-m-d H:i:s'));
        $recent = $this->conversation($connection, (new \DateTimeImmutable('-23 months'))->format('Y-m-d H:i:s'));

        $tester = $this->tester();
        $tester->execute(['--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('DRY RUN', $tester->getDisplay());
        self::assertStringContainsString('Would delete', $tester->getDisplay());
        self::assertTrue($this->exists($connection, $old));
        self::assertTrue($this->exists($connection, $recent));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertFalse($this->exists($connection, $old), 'older than the default 24 months');
        self::assertTrue($this->exists($connection, $recent));
    }

    public function testRejectsDangerousOrInvalidPeriod(): void
    {
        $tester = $this->tester();

        foreach (['24 hours', '1 week', 'yesterday', 'nonsense', '-24 months'] as $period) {
            self::assertSame(Command::INVALID, $tester->execute(['--older-than' => $period]), $period);
        }
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('ai:purge-conversations'));
    }

    private function conversation(Connection $connection, string $startedAt): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO ai_conversations (id, guest_id, started_at, moderation_strikes) VALUES (?, ?, ?, 0)',
            [$id, Uuid::uuid4()->toString(), $startedAt],
        );

        return $id;
    }

    private function exists(Connection $connection, string $id): bool
    {
        return $connection->fetchOne('SELECT 1 FROM ai_conversations WHERE id = ?', [$id]) !== false;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
