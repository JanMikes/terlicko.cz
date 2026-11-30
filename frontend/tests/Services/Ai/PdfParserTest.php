<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;
use Terlicko\Web\Services\Ai\PdfParser;

final class PdfParserTest extends TestCase
{
    public function testCleanTextKeepsLineAndParagraphBreaks(): void
    {
        $raw = "Obecně závazná vyhláška\r\n\r\n\r\n\r\nČl. 1\t\tÚvodní   ustanovení  \n(1) Obec\u{00A0}Těrlicko zavádí poplatek.\fČl. 2 Poplatník\n";

        $clean = (new PdfParser(new Parser(), '/app'))->cleanText($raw);

        self::assertSame(
            "Obecně závazná vyhláška\n\nČl. 1 Úvodní ustanovení\n(1) Obec Těrlicko zavádí poplatek.\nČl. 2 Poplatník",
            $clean,
        );
    }

    public function testDrawingLabelsAreNotProse(): void
    {
        $parser = new PdfParser(new Parser(), '/app');
        $labels = implode("\n", array_merge(...array_fill(0, 30, ['LU', 'MU.z', 'PU', 'AP 12'])));

        self::assertFalse($parser->looksLikeProse($labels));
    }

    public function testRegulationWithFeeTableIsProse(): void
    {
        $parser = new PdfParser(new Parser(), '/app');
        $sentences = array_fill(0, 20, 'Poplatník je povinen uhradit poplatek za odpad nejpozději do konce března.');
        $table = array_merge(...array_fill(0, 15, ['Sazba', '600 Kč', 'Osvobození']));

        self::assertTrue($parser->looksLikeProse(implode("\n", [...$sentences, ...$table])));
    }
}
