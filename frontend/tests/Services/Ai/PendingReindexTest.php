<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Entity\AiDocument;
use Terlicko\Web\Repository\AiDocumentRepository;
use Terlicko\Web\Services\Ai\AiReindexQueue;
use Terlicko\Web\Services\Ai\IngestionService;
use Terlicko\Web\Services\Ai\PendingReindexProcessor;
use Terlicko\Web\Services\Strapi\StrapiApiClient;
use Terlicko\Web\Value\Ai\AiContentItem;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;

/**
 * Strapi webhook queue -> ai:ingest-pending, with Strapi and OpenAI faked.
 */
final class PendingReindexTest extends KernelTestCase
{
    private const string FAQ_URL = 'https://terlicko.cz/obecni-urad/poplatky#terka-faq-doc1';

    /** @var list<array<string, mixed>> FAQ entries Strapi currently serves */
    private array $faqEntries = [];

    private int $faqStatus = 200;

    private int $strapiRequests = 0;

    private bool $embeddingsFail = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $container->set('openai.client', new MockHttpClient(function (): MockResponse {
            if ($this->embeddingsFail) {
                return new MockResponse('{"error":{"message":"Rate limit"}}', ['http_code' => 429]);
            }

            return new MockResponse(json_encode([
                'data' => [['embedding' => array_fill(0, 1536, 0.01)]],
                'model' => 'text-embedding-3-small',
                'usage' => ['total_tokens' => 10],
            ], JSON_THROW_ON_ERROR));
        }, 'https://api.openai.com/v1/'));

        $strapi = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->strapiRequests++;
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($path === '/api/terka-faqs' && $this->faqStatus !== 200) {
                return new MockResponse('{"error":{"status":403}}', ['http_code' => $this->faqStatus]);
            }

            if ($path === '/api/upload/files') {
                return new MockResponse('[]'); // media library listing is a plain array
            }

            return new MockResponse(json_encode(['data' => $path === '/api/terka-faqs' ? $this->faqEntries : []], JSON_THROW_ON_ERROR));
        }, 'http://strapi');

        // A fresh in-memory cache each run: the webhook clears the Strapi cache on prod
        $container->set(StrapiApiClient::class, new StrapiApiClient($strapi, new TagAwareAdapter(new ArrayAdapter())));
    }

    public function testWebhookPayloadsMapToReindexRequests(): void
    {
        self::assertSame(
            ['source' => 'faq', 'reference' => 'abc', 'event' => 'entry.publish'],
            AiReindexQueue::requestFromWebhook(['event' => 'entry.publish', 'model' => 'terka-faq', 'uid' => 'api::terka-faq.terka-faq', 'entry' => ['documentId' => 'abc']]),
        );
        self::assertSame(
            ['source' => 'uredni_deska', 'reference' => 'x1', 'event' => 'entry.update'],
            AiReindexQueue::requestFromWebhook(['event' => 'entry.update', 'uid' => 'api::uredni-deska.uredni-deska', 'entry' => ['documentId' => 'x1']]),
        );
        self::assertSame('sekce', AiReindexQueue::requestFromWebhook(['event' => 'entry.update', 'uid' => 'api::menu.menu', 'entry' => []])['source'] ?? null);
        self::assertSame(
            ['source' => 'media', 'reference' => 'https://terlicko.cz/uploads/vyhlaska_1a2b.pdf', 'event' => 'media.delete'],
            AiReindexQueue::requestFromWebhook(['event' => 'media.delete', 'media' => ['url' => '/uploads/vyhlaska_1a2b.pdf']]),
        );

        // Content that does not feed the AI index, or garbage
        self::assertNull(AiReindexQueue::requestFromWebhook(['event' => 'entry.update', 'uid' => 'api::tagy.tagy', 'entry' => ['documentId' => 'x']]));
        self::assertNull(AiReindexQueue::requestFromWebhook(['event' => 'media.create', 'media' => []]));
        self::assertNull(AiReindexQueue::requestFromWebhook(['foo' => 'bar']));
    }

    public function testPublishedFaqIsIndexedAndUnpublishedOneRemoved(): void
    {
        $this->faqEntries = [$this->faq()];
        $this->queue()->schedule('faq', 'doc1', 'entry.create');
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');

        self::assertSame(0, $this->runCommand());

        $document = $this->repository()->findBySourceUrl(self::FAQ_URL);
        self::assertInstanceOf(AiDocument::class, $document);
        self::assertSame('faq', $document->getType());
        self::assertSame('Kolik stojí poplatek za psa?', $document->getTitle());
        self::assertSame([], $this->queue()->pending());

        $this->faqEntries = [];
        $this->queue()->schedule('faq', 'doc1', 'entry.unpublish');
        self::assertSame(0, $this->runCommand());

        self::assertNull($this->repository()->findBySourceUrl(self::FAQ_URL));
        self::assertSame([], $this->queue()->pending());
    }

    public function testChangeQueuedDuringARunIsKept(): void
    {
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');
        $lastId = $this->queue()->pending()[0]['id'] ?? 0;

        // The editor saves again while the run is processing
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');
        $this->queue()->complete($lastId);

        self::assertCount(1, $this->queue()->pending());
    }

    public function testOnlyPdfsAndImagesAreTreatedAsIndexableAttachments(): void
    {
        self::assertTrue(PendingReindexProcessor::isIndexableFile('https://terlicko.cz/uploads/vyhlaska_1.PDF'));
        self::assertTrue(PendingReindexProcessor::isIndexableFile('https://terlicko.cz/uploads/plakat.jpeg'));
        self::assertFalse(PendingReindexProcessor::isIndexableFile('https://terlicko.cz/uploads/zadost.docx'));
        self::assertFalse(PendingReindexProcessor::isIndexableFile('https://terlicko.cz/uploads/video.mp4'));
    }

    public function testOnlyTheChangedTypeIsPruned(): void
    {
        $ingestion = self::getContainer()->get(IngestionService::class);
        $ingestion->ingestContentItem(new AiContentItem('Ples', 'Obecní ples.', new AiDocumentMetadata('aktualita', 'https://terlicko.cz/aktualita/ples')));

        // An aktualita is not touched by a FAQ change, even though Strapi lists no aktuality here
        $this->faqEntries = [$this->faq()];
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');
        $this->runCommand();

        self::assertNotNull($this->repository()->findBySourceUrl('https://terlicko.cz/aktualita/ples'));
        self::assertNotNull($this->repository()->findBySourceUrl(self::FAQ_URL));
    }

    public function testFaqWithoutPermissionKeepsIndexedAnswers(): void
    {
        $this->faqEntries = [$this->faq()];
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');
        $this->runCommand();

        $this->faqStatus = 403;
        $this->queue()->schedule('faq', 'doc1', 'entry.update');
        $tester = $this->commandTester();
        self::assertSame(0, $tester->execute([]));

        self::assertStringContainsString('Skipped "faq"', $tester->getDisplay());
        self::assertNotNull($this->repository()->findBySourceUrl(self::FAQ_URL));
    }

    public function testNightlyIngestGoesOnWithoutFaqPermissionAndKeepsAnswers(): void
    {
        $this->faqEntries = [$this->faq()];
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');
        $this->runCommand();

        // Deployed before the token permission was granted: Strapi answers 403
        $this->faqStatus = 403;
        $tester = $this->commandTester('ai:ingest');

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('FAQ (Terka – otázky a odpovědi) skipped', $tester->getDisplay());
        self::assertNotNull($this->repository()->findBySourceUrl(self::FAQ_URL));
    }

    public function testFailingRunIsRetriedAndDroppedAfterMaxAttempts(): void
    {
        $this->faqEntries = [$this->faq()];
        $this->embeddingsFail = true;
        $this->queue()->schedule('faq', 'doc1', 'entry.publish');

        for ($run = 1; $run < AiReindexQueue::MAX_ATTEMPTS; $run++) {
            $this->runCommand();
            self::assertSame($run, $this->queue()->pending()[0]['attempts'] ?? null);
        }

        $this->runCommand();
        self::assertSame([], $this->queue()->pending());
        self::assertNull($this->repository()->findBySourceUrl(self::FAQ_URL));
    }

    public function testEmptyQueueDoesNotCallStrapi(): void
    {
        self::assertSame(0, $this->runCommand());
        self::assertSame(0, $this->strapiRequests);
    }

    private function runCommand(): int
    {
        return $this->commandTester()->execute([]);
    }

    private function commandTester(string $command = 'ai:ingest-pending'): CommandTester
    {
        // Like on prod, where the webhook that queued the change also cleared the Strapi cache
        self::getContainer()->get(StrapiApiClient::class)->clearCache();

        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester((new Application($kernel))->find($command));
    }

    private function queue(): AiReindexQueue
    {
        return self::getContainer()->get(AiReindexQueue::class);
    }

    private function repository(): AiDocumentRepository
    {
        return self::getContainer()->get(AiDocumentRepository::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function faq(): array
    {
        return [
            'documentId' => 'doc1',
            'Otazka' => 'Kolik stojí poplatek za psa?',
            'Odpoved' => 'Za prvního psa 300 Kč ročně.',
            'Klicova_slova' => 'pes, psí známka',
            'Kategorie' => null,
            'Platnost_do' => null,
            'Zdroj_url' => '/obecni-urad/poplatky',
            'publishedAt' => '2026-11-20T09:00:00.000Z',
        ];
    }
}
