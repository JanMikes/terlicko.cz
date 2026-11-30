<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Value\Ai;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;

final class AiDocumentMetadataTest extends TestCase
{
    public function testJsonHasExactlyTheContractKeys(): void
    {
        $metadata = new AiDocumentMetadata(
            type: 'uredni_deska',
            url: 'https://terlicko.cz/uredni-deska/dokument/vyhlaska',
            publishedAt: new DateTimeImmutable('2026-03-01 10:00:00'),
            validUntil: new DateTimeImmutable('2026-03-31'),
        );

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($metadata->toJson(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([
            'type' => 'uredni_deska',
            'published_at' => '2026-03-01',
            'valid_until' => '2026-03-31',
            'event_date' => null,
            'url' => 'https://terlicko.cz/uredni-deska/dokument/vyhlaska',
            'parent_title' => null,
        ], $decoded);
    }

    public function testRejectsUnknownType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiDocumentMetadata(type: 'webpage', url: 'https://terlicko.cz/');
    }

    public function testChunkHeader(): void
    {
        $event = new AiDocumentMetadata(
            type: 'kalendar_akci',
            url: 'https://terlicko.cz/kalendar-akci/ples',
            validUntil: new DateTimeImmutable('2026-02-08'),
            eventDate: new DateTimeImmutable('2026-02-07'),
        );

        self::assertSame("Dokument: Ples\nTermín: 07.02.2026\nPlatnost do: 08.02.2026", $event->chunkHeader('Ples'));
        self::assertSame('Dokument: Sekce', (new AiDocumentMetadata('sekce', 'https://terlicko.cz/x'))->chunkHeader('Sekce'));
    }
}
