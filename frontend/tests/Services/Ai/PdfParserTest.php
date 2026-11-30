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

        $clean = (new PdfParser(new Parser()))->cleanText($raw);

        self::assertSame(
            "Obecně závazná vyhláška\n\nČl. 1 Úvodní ustanovení\n(1) Obec Těrlicko zavádí poplatek.\nČl. 2 Poplatník",
            $clean,
        );
    }
}
