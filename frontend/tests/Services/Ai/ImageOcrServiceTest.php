<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Services\Ai\ModelProfile;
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

    public function testScannedPdfIsSentInlineAndCleaned(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $body = $options['body'] ?? '';
            $sent = json_decode(is_string($body) ? $body : '', true, flags: JSON_THROW_ON_ERROR);

            return new MockResponse((string) json_encode([
                'choices' => [['message' => ['content' => "```\nUZAVŘENÍ MANŽELSTVÍ\nObřady každý první čtvrtek\n```"]]],
                'model' => 'gpt-6-luna',
                'usage' => ['total_tokens' => 10],
            ]));
        });
        $service = new ImageOcrService($client, new ModelProfile('gpt-6-luna', 'none'));

        $result = $service->extractTextFromPdf('%PDF-1.4 fake', 'svatby.pdf');

        self::assertSame("UZAVŘENÍ MANŽELSTVÍ\nObřady každý první čtvrtek", $result['text']);
        /** @var array{reasoning_effort: string, messages: list<array{content: list<array<string, mixed>>}>} $sent */
        self::assertSame('none', $sent['reasoning_effort']);
        self::assertSame(
            ['filename' => 'svatby.pdf', 'file_data' => 'data:application/pdf;base64,' . base64_encode('%PDF-1.4 fake')],
            $sent['messages'][0]['content'][1]['file'],
        );
    }
}
