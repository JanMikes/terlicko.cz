<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Services\Ai\ModelProfile;
use Terlicko\Web\Services\Ai\OpenAiChatService;

final class ModelProfileTest extends TestCase
{
    public function testClassicModelSendsTemperatureAndNoReasoningEffort(): void
    {
        $profile = ModelProfile::fromEnv('gpt-4o-mini', '');

        self::assertFalse($profile->isReasoning());
        self::assertSame(
            ['model' => 'gpt-4o-mini', 'max_completion_tokens' => 1000, 'temperature' => 0.7],
            $profile->requestParams(1000, 0.7),
        );
    }

    public function testReasoningModelDropsTemperatureAndSendsEffort(): void
    {
        $params = ModelProfile::fromEnv('gpt-6-luna', 'none')->requestParams(1000, 0.7);

        self::assertSame(['model' => 'gpt-6-luna', 'max_completion_tokens' => 1000, 'reasoning_effort' => 'none'], $params);
    }

    public function testReasoningEffortAboveNoneGetsHeadroomForReasoningTokens(): void
    {
        $params = ModelProfile::fromEnv('gpt-6.1-terra', 'low')->requestParams(100, 0.3);

        self::assertGreaterThan(100, $params['max_completion_tokens']);
        self::assertArrayNotHasKey('temperature', $params);
    }

    public function testChatServiceSendsProfileParamsToOpenAi(): void
    {
        $sent = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            self::assertIsString($options['body']);
            $sent = json_decode($options['body'], true);

            return new MockResponse((string) json_encode([
                'choices' => [['message' => ['content' => 'Ahoj']]],
                'model' => 'gpt-6-luna',
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ]));
        });

        (new OpenAiChatService($client, new ModelProfile('gpt-6-luna', 'none')))
            ->generateCompletion([['role' => 'user', 'content' => 'x']]);

        self::assertIsArray($sent);
        self::assertSame('gpt-6-luna', $sent['model']);
        self::assertSame('none', $sent['reasoning_effort']);
        self::assertArrayNotHasKey('temperature', $sent);
        self::assertArrayNotHasKey('max_tokens', $sent);
    }
    public function testSystemPromptCarriesTodaysPragueDate(): void
    {
        $sent = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            self::assertIsString($options['body']);
            $sent = json_decode($options['body'], true);

            return new MockResponse((string) json_encode([
                'choices' => [['message' => ['content' => 'x']]],
                'model' => 'm',
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ]));
        });

        // 23:30 UTC on Sunday 2026-11-29 is already Monday 30. 11. in Prague
        $clock = new MockClock(new \DateTimeImmutable('2026-11-29 23:30:00', new \DateTimeZone('UTC')));
        (new OpenAiChatService($client, new ModelProfile('m'), $clock))->generateCompletion([['role' => 'user', 'content' => 'x']]);

        /** @var array{messages: list<array{content: string}>} $sent */
        self::assertStringContainsString('DNEŠNÍ DATUM: pondělí 30. 11. 2026', $sent['messages'][0]['content']);
    }
}
