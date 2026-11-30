<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Services\Ai\ModelProfile;
use Terlicko\Web\Services\Ai\QueryNormalizerService;

final class QueryNormalizerServiceTest extends TestCase
{
    private const array HISTORY = [
        ['role' => 'user', 'content' => 'Kdy je svoz bioodpadu?'],
        ['role' => 'assistant', 'content' => 'Bioodpad se sváží každé pondělí od dubna do listopadu.'],
    ];

    public function testFollowUpIsRewrittenUsingHistory(): void
    {
        /** @var list<array<string, mixed>> $requests */
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            \assert(\is_string($options['body']));
            /** @var array<string, mixed> $body */
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $requests[] = $body;

            return $this->completion('„Kolik stojí popelnice na bioodpad?“');
        });
        $service = new QueryNormalizerService($client, new ArrayAdapter(), new ModelProfile('utility-model', 'low'));

        $rewritten = $service->rewriteWithHistory('a kolik stojí popelnice?', self::HISTORY);

        self::assertSame('Kolik stojí popelnice na bioodpad?', $rewritten);
        self::assertCount(1, $requests);
        // Model params come from the profile (reasoning model: no temperature)
        self::assertSame('utility-model', $requests[0]['model']);
        self::assertSame('low', $requests[0]['reasoning_effort']);
        self::assertArrayNotHasKey('temperature', $requests[0]);
        /** @var array<array{content: string}> $messages */
        $messages = $requests[0]['messages'];
        self::assertStringContainsString('Kdy je svoz bioodpadu?', $messages[1]['content']);
        self::assertStringContainsString('a kolik stojí popelnice?', $messages[1]['content']);
    }

    public function testCacheKeyDependsOnHistory(): void
    {
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls): MockResponse {
            $calls++;

            return $this->completion("Otázka $calls");
        });
        $service = new QueryNormalizerService($client, new ArrayAdapter(), new ModelProfile('utility-model'));

        self::assertSame('Otázka 1', $service->rewriteWithHistory('a kdy?', self::HISTORY));
        self::assertSame('Otázka 1', $service->rewriteWithHistory('a kdy?', self::HISTORY), 'same history is cached');

        $otherHistory = [['role' => 'user', 'content' => 'Kdy je ples?'], ['role' => 'assistant', 'content' => 'V sobotu.']];
        self::assertSame('Otázka 2', $service->rewriteWithHistory('a kdy?', $otherHistory), 'different history is not served from cache');
        self::assertSame(2, $calls);
    }

    public function testWithoutHistoryNoLlmCallIsMade(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            self::fail('No request expected without history');
        });
        $service = new QueryNormalizerService($client, new ArrayAdapter(), new ModelProfile('utility-model'));

        self::assertSame('Kdy je svoz bioodpadu?', $service->rewriteWithHistory('Kdy je svoz bioodpadu?', []));
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testEmptyOutputFallsBackToRawMessageAndIsNotCached(): void
    {
        $client = new MockHttpClient([
            $this->completion(''),
            $this->completion('Kdy se platí poplatek za psa?'),
        ]);
        $service = new QueryNormalizerService($client, new ArrayAdapter(), new ModelProfile('utility-model'));

        self::assertSame('a kdy?', $service->rewriteWithHistory('a kdy?', self::HISTORY));
        self::assertSame('Kdy se platí poplatek za psa?', $service->rewriteWithHistory('a kdy?', self::HISTORY));
    }

    public function testHttpErrorFallsBackToRawMessage(): void
    {
        $client = new MockHttpClient(new MockResponse('{"error":{"message":"boom"}}', ['http_code' => 500]));
        $service = new QueryNormalizerService($client, new ArrayAdapter(), new ModelProfile('utility-model'));

        self::assertSame('a kdy?', $service->rewriteWithHistory('a kdy?', self::HISTORY));
    }

    private function completion(string $content): MockResponse
    {
        return new MockResponse(json_encode(['choices' => [['message' => ['content' => $content]]]], JSON_THROW_ON_ERROR));
    }
}
