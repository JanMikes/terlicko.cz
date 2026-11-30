<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Terlicko\Web\Services\Ai\ImageOcrService;

final class ImageOcrServiceTest extends TestCase
{
    #[DataProvider('noTextProvider')]
    public function testNearEmptyOutputCountsAsNoText(string $raw): void
    {
        self::assertSame('', ImageOcrService::cleanOcrText($raw));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noTextProvider(): iterable
    {
        yield 'empty fences' => ["```\n```"];
        yield 'page number' => ['3'];
        yield 'clock-like fragment' => ['10:89'];
        yield 'short word' => ['RADOST'];
    }

    public function testStripsCodeFencesAndKeepsText(): void
    {
        $raw = "```plaintext\nVOLBY DO ZASTUPITELSTEV OBCÍ\n9.10.2026 14 - 22 hod.\n```";

        self::assertSame("VOLBY DO ZASTUPITELSTEV OBCÍ\n9.10.2026 14 - 22 hod.", ImageOcrService::cleanOcrText($raw));
    }

    public function testKeepsShortButMeaningfulNotice(): void
    {
        self::assertSame('MATRIKA A EVIDENCE OBYVATEL', ImageOcrService::cleanOcrText('MATRIKA A EVIDENCE OBYVATEL'));
    }
}
