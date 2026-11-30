<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Terlicko\Web\Services\Ai\TextSanitizer;

final class TextSanitizerTest extends TestCase
{
    public function testValidUtf8IsUntouched(): void
    {
        self::assertSame('Těrlicko – Žďár, příliš žluťoučký kůň', TextSanitizer::sanitizeUtf8('Těrlicko – Žďár, příliš žluťoučký kůň'));
    }

    /**
     * Regression: a few stray Windows-1250 bytes (one embedded PDF font) made the WHOLE
     * newsletter get re-encoded as ISO-8859-1 -> "TÄ›rlicko" mojibake in every chunk.
     */
    public function testStrayWindows1250BytesAreRepairedWithoutMangling(): void
    {
        $text = "Zpravodaj Těrlicko\nSve\x9a\xedc\xedch slavností se účastnilo 200 občanů.";

        $result = TextSanitizer::sanitizeUtf8($text);

        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
        self::assertStringContainsString('Zpravodaj Těrlicko', $result);
        self::assertStringContainsString('Svešících slavností se účastnilo 200 občanů.', $result);
        self::assertStringNotContainsString('Ä', $result);
    }

    public function testPureWindows1250TextIsDecoded(): void
    {
        $text = (string) iconv('UTF-8', 'Windows-1250', 'Obec Těrlicko, úřední deska');

        self::assertSame('Obec Těrlicko, úřední deska', TextSanitizer::sanitizeUtf8($text));
    }
}
