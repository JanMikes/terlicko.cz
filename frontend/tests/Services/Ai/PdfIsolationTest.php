<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Terlicko\Web\Services\Ai\PdfParser;

final class PdfIsolationTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pdf-isolation-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testChildProcessReturnsTheText(): void
    {
        $path = $this->dir . '/ok.pdf';
        file_put_contents($path, self::pdf('Cl. 1 Svoz odpadu probiha v pondeli'));

        $text = $this->parser()->extractTextIsolated($path);

        self::assertStringContainsString('Svoz odpadu probiha v pondeli', $text);
    }

    public function testBrokenPdfFailsAloneWithAnException(): void
    {
        $path = $this->dir . '/broken.pdf';
        file_put_contents($path, "%PDF-1.4\nthis is not a pdf");

        $this->expectException(\RuntimeException::class);
        $this->parser()->extractTextIsolated($path);
    }

    private function parser(): PdfParser
    {
        return static::getContainer()->get(PdfParser::class);
    }

    /** Minimal valid single-page PDF with a correct xref table. */
    private static function pdf(string $text): string
    {
        $stream = "BT /F1 12 Tf 20 100 Td ({$text}) Tj ET";
        $objects = [
            '<</Type/Catalog/Pages 2 0 R>>',
            '<</Type/Pages/Kids[3 0 R]/Count 1>>',
            '<</Type/Page/Parent 2 0 R/MediaBox[0 0 400 144]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
            '<</Length ' . strlen($stream) . ">>\nstream\n{$stream}\nendstream",
            '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<</Size " . (count($objects) + 1) . "/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
