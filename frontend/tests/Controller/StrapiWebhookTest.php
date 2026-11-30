<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Terlicko\Web\Services\Ai\AiReindexQueue;
use Terlicko\Web\Services\Strapi\StrapiApiClient;

/**
 * The Strapi webhook clears the cache and only QUEUES the AI re-index (no ingesting in the request).
 */
final class StrapiWebhookTest extends WebTestCase
{
    public function testPublishOfAiContentIsQueued(): void
    {
        $client = $this->client();

        $this->post($client, 'sometoken', [
            'event' => 'entry.publish',
            'model' => 'terka-faq',
            'uid' => 'api::terka-faq.terka-faq',
            'entry' => ['id' => 4, 'documentId' => 'b8jaxobb5fh2okua6t1mmpx9', 'Otazka' => 'Kde zaplatím poplatek za odpad?'],
        ]);

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame(['success' => true, 'ai_reindex' => true], json_decode((string) $client->getResponse()->getContent(), true));

        $pending = $this->queue()->pending();
        self::assertCount(1, $pending);
        self::assertSame(['faq', 'b8jaxobb5fh2okua6t1mmpx9', 'entry.publish'], [$pending[0]['source'], $pending[0]['reference'], $pending[0]['event']]);
    }

    public function testUnrelatedOrEmptyPayloadStillClearsCache(): void
    {
        $client = $this->client();

        $this->post($client, 'sometoken', ['event' => 'entry.update', 'uid' => 'api::tagy.tagy', 'entry' => ['documentId' => 'x']]);
        self::assertSame(['success' => true, 'ai_reindex' => false], json_decode((string) $client->getResponse()->getContent(), true));

        $client->request('POST', '/webhook/strapi-clear-cache', server: ['HTTP_X_STRAPI_WEBHOOK_TOKEN' => 'sometoken']);
        self::assertSame(200, $client->getResponse()->getStatusCode());

        self::assertSame([], $this->queue()->pending());
    }

    public function testInvalidTokenIsRejectedAndNothingQueued(): void
    {
        $client = $this->client();

        $this->post($client, 'wrong', ['event' => 'entry.publish', 'uid' => 'api::aktuality.aktuality', 'entry' => ['documentId' => 'x']]);

        self::assertSame(401, $client->getResponse()->getStatusCode());
        self::assertSame([], $this->queue()->pending());
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        // No Redis in CI: the cache being cleared lives in memory
        static::getContainer()->set(StrapiApiClient::class, new StrapiApiClient(new MockHttpClient(), new TagAwareAdapter(new ArrayAdapter())));

        return $client;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(KernelBrowser $client, string $token, array $payload): void
    {
        $client->request('POST', '/webhook/strapi-clear-cache', server: [
            'HTTP_X_STRAPI_WEBHOOK_TOKEN' => $token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function queue(): AiReindexQueue
    {
        return static::getContainer()->get(AiReindexQueue::class);
    }
}
