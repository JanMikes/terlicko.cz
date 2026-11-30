<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Terlicko\Web\Services\Ai\CitationFormatter;
use Terlicko\Web\Services\Ai\ContextBuilder;

final class ContextBuilderTest extends TestCase
{
    public function testChunksOfTheSameUrlShareOneSourceNumber(): void
    {
        $result = (new ContextBuilder())->buildContext([
            $this->chunk('/a', 'A', 'first of A'),
            $this->chunk('/a', 'A', 'second of A'),
            $this->chunk('/b', 'B', 'only B'),
        ]);

        self::assertStringContainsString("[Zdroj 1: A", $result['context']);
        self::assertSame(2, substr_count($result['context'], '[Zdroj 1: A'));
        self::assertStringContainsString("[Zdroj 2: B", $result['context']);
        self::assertSame([1, 2], array_column($result['sources'], 'index'));
        self::assertSame(['/a', '/b'], array_column($result['sources'], 'url'));
    }

    public function testOversizedChunkIsSkippedNotStoppingTheLoop(): void
    {
        $result = (new ContextBuilder())->buildContext([
            $this->chunk('/small1', 'S1', 'short'),
            $this->chunk('/huge', 'H', str_repeat('x', 5000)),
            $this->chunk('/small2', 'S2', 'short too'),
        ], maxTokens: 200);

        self::assertSame(['/small1', '/small2'], array_column($result['sources'], 'url'));
    }

    public function testDefaultBudgetFitsManyFullSizeChunks(): void
    {
        $results = [];
        for ($i = 1; $i <= 15; $i++) {
            $results[] = $this->chunk("/doc{$i}", "Doc {$i}", str_repeat('slovo ', 330)); // ~2000 chars, a full chunk
        }

        self::assertGreaterThanOrEqual(10, count((new ContextBuilder())->buildContext($results)['sources']));
    }

    public function testAtMostThreeChunksPerSource(): void
    {
        $results = array_map(fn (int $i): array => $this->chunk('/long.pdf', 'Long', "part {$i}"), range(1, 6));
        $results[] = $this->chunk('/other', 'Other', 'other');

        $context = (new ContextBuilder())->buildContext($results)['context'];

        self::assertSame(3, substr_count($context, 'Zdroj 1: Long'));
        self::assertStringContainsString('Zdroj 2: Other', $context);
    }

    public function testMetadataDatesAndTypeAppearInHeader(): void
    {
        $chunk = $this->chunk('/deska/123', 'Oznámení o přerušení dodávky vody', 'text');
        $chunk['metadata'] = json_encode(['type' => 'uredni_deska', 'published_at' => '2026-11-02', 'valid_until' => '2026-11-20', 'url' => '/deska/123'], JSON_THROW_ON_ERROR);

        $context = (new ContextBuilder())->buildContext([$chunk])['context'];

        self::assertStringContainsString('úřední deska', $context);
        self::assertStringContainsString('zveřejněno 2. 11. 2026', $context);
        self::assertStringContainsString('platí do 20. 11. 2026', $context);
    }

    public function testCitationIndexSurvivesDisplayReordering(): void
    {
        $sources = (new ContextBuilder())->buildContext([
            $this->chunk('/doc.pdf', 'Vyhláška', 'pdf text', 'pdf'),
            $this->chunk('/page', 'Stránka', 'page text', 'webpage'),
        ])['sources'];

        $api = (new CitationFormatter())->formatForApi($sources);
        $byUrl = array_column([...$api['initial'], ...$api['expanded']], 'index', 'url');

        // Webpage is displayed first, but [[1]] must still mean the PDF the model saw as Zdroj 1
        self::assertSame('/page', $api['initial'][0]['url']);
        self::assertSame(1, $byUrl['/doc.pdf']);
        self::assertSame(2, $byUrl['/page']);
    }

    /**
     * @return array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null}
     */
    private function chunk(string $url, string $title, string $content, string $type = 'webpage'): array
    {
        return ['chunk_id' => uniqid(), 'document_id' => md5($url), 'content' => $content, 'source_url' => $url, 'title' => $title, 'document_type' => $type, 'metadata' => null];
    }

    public function testFaqAnswerIsLabelledAndCitedByItsPublicUrl(): void
    {
        $url = 'https://terlicko.cz/obecni-urad/poplatky#terka-faq-abc';
        $chunk = $this->chunk($url, 'Kolik stojí poplatek za psa?', "Otázka: Kolik stojí poplatek za psa?\n\nOdpověď:\n300 Kč ročně.", 'faq');
        $chunk['metadata'] = json_encode(['type' => 'faq', 'published_at' => '2026-11-20', 'valid_until' => null, 'event_date' => null, 'url' => $url, 'parent_title' => null], JSON_THROW_ON_ERROR);

        $result = (new ContextBuilder())->buildContext([
            $this->chunk('/doc.pdf', 'Vyhláška o poplatcích', 'pdf text', 'pdf'),
            $chunk,
        ]);

        self::assertStringContainsString('[Zdroj 2: Kolik stojí poplatek za psa? | ověřená odpověď úřadu | zveřejněno 20. 11. 2026 | ' . $url . ']', $result['context']);

        // Shown first among the sources (like web pages), still cited as [[2]]
        $api = (new CitationFormatter())->formatForApi($result['sources']);
        self::assertSame($url, $api['initial'][0]['url']);
        self::assertSame('faq', $api['initial'][0]['type']);
        self::assertSame(2, $api['initial'][0]['index']);
    }
}
