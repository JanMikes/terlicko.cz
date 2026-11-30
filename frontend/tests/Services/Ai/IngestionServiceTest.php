<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Entity\AiDocument;
use Terlicko\Web\Repository\AiDocumentRepository;
use Terlicko\Web\Services\Ai\IngestionService;
use Terlicko\Web\Value\Ai\AiContentItem;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;

final class IngestionServiceTest extends KernelTestCase
{
    /** @var list<string> texts sent to the embeddings API */
    private array $embeddedTexts = [];

    private bool $embeddingsFail = false;

    protected function setUp(): void
    {
        self::bootKernel();

        self::getContainer()->set('openai.client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ($this->embeddingsFail) {
                return new MockResponse('{"error":{"message":"Rate limit"}}', ['http_code' => 429]);
            }

            /** @var array{input: string} $body */
            $body = json_decode(is_string($options['body'] ?? null) ? $options['body'] : '{}', true);
            $this->embeddedTexts[] = $body['input'];

            return new MockResponse(json_encode([
                'data' => [['embedding' => array_fill(0, 1536, 0.01)]],
                'model' => 'text-embedding-3-small',
                'usage' => ['total_tokens' => 10],
            ], JSON_THROW_ON_ERROR));
        }, 'https://api.openai.com/v1/'));
    }

    public function testStoresMetadataUpdatesTitleAndSkipsUnchanged(): void
    {
        $service = self::getContainer()->get(IngestionService::class);

        $result = $service->ingestContentItem($this->item('Ples 2026'));
        self::assertSame('created', $result['status']);
        self::assertStringStartsWith("Dokument: Ples 2026\nTermín: 05.12.2026\n\n", $this->embeddedTexts[0]);
        self::assertStringContainsString('[Program](https://terlicko.cz/uploads/program_plesu.pdf)', $this->embeddedTexts[0]);

        self::assertSame('unchanged', $service->ingestContentItem($this->item('Ples 2026'))['status']);

        self::assertSame('updated', $service->ingestContentItem($this->item('Obecní ples 2026'))['status']);

        $document = $this->document();
        self::assertSame('Obecní ples 2026', $document->getTitle());
        self::assertSame('webpage', $document->getType());
        self::assertSame([
            'type' => 'kalendar_akci',
            'published_at' => null,
            'valid_until' => null,
            'event_date' => '2026-12-05',
            'url' => 'https://terlicko.cz/kalendar-akci/ples',
            'parent_title' => null,
        ], json_decode((string) $document->getMetadata(), true));
        self::assertCount(1, $document->getChunks());
    }

    public function testFailedEmbeddingKeepsOldVersionForRetry(): void
    {
        $service = self::getContainer()->get(IngestionService::class);
        $service->ingestContentItem($this->item('Ples 2026'));
        $oldHash = $this->document()->getContentHash();

        $this->embeddingsFail = true;
        try {
            $service->ingestContentItem($this->item('Obecní ples 2026'));
            self::fail('Embedding failure must propagate');
        } catch (\RuntimeException) {
        }

        $this->embeddingsFail = false;
        // another document is ingested (and flushed) after the failure
        $service->ingestContentItem(new AiContentItem('Jiná akce', 'Text.', new AiDocumentMetadata('sekce', 'https://terlicko.cz/jina')));

        $document = $this->document();
        self::assertSame($oldHash, $document->getContentHash());
        self::assertSame('Ples 2026', $document->getTitle());
        self::assertCount(1, $document->getChunks());

        self::assertSame('updated', $service->ingestContentItem($this->item('Obecní ples 2026'))['status']);
    }

    public function testPruneDeletesUnseenDocumentsWithTheirChunks(): void
    {
        $service = self::getContainer()->get(IngestionService::class);
        $repository = self::getContainer()->get(AiDocumentRepository::class);

        $service->ingestContentItem($this->item('Ples 2026'));
        $keptUrls = array_fill_keys(array_values(array_filter(
            $repository->findAllSourceUrls(),
            static fn (string $url): bool => $url !== 'https://terlicko.cz/kalendar-akci/ples',
        )), true);

        // Nothing seen -> blocked, nothing deleted
        $blocked = $service->prune([]);
        self::assertTrue($blocked->blocked);
        self::assertNotNull($repository->findBySourceUrl('https://terlicko.cz/kalendar-akci/ples'));

        $plan = $service->prune($keptUrls, force: true);
        self::assertSame(['https://terlicko.cz/kalendar-akci/ples'], array_values($plan->toDelete));
        self::assertNull($repository->findBySourceUrl('https://terlicko.cz/kalendar-akci/ples'));
    }

    private function item(string $title): AiContentItem
    {
        return new AiContentItem(
            title: $title,
            normalizedText: "**Termín:** 05.12.2026 18:00\n\n**Přílohy:**\n- [Program](https://terlicko.cz/uploads/program_plesu.pdf)",
            metadata: new AiDocumentMetadata(
                type: 'kalendar_akci',
                url: 'https://terlicko.cz/kalendar-akci/ples',
                eventDate: new DateTimeImmutable('2026-12-05 18:00'),
            ),
        );
    }

    private function document(): AiDocument
    {
        $repository = self::getContainer()->get(AiDocumentRepository::class);
        $document = $repository->findBySourceUrl('https://terlicko.cz/kalendar-akci/ples');
        self::assertNotNull($document);

        return $document;
    }
}
