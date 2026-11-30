<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Controller\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Services\Ai\ConversationManager;

/**
 * The streamed answer tells the UI (event `message_saved`) whether to offer passing
 * the question to the municipal office: only for "no information" answers, never off-topic.
 */
final class SendMessageHandoffFlagTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function answers(): iterable
    {
        yield 'no information' => ['K tomuto tématu nemám konkrétní informace. Doporučuji obrátit se na obecní úřad.', true];
        yield 'regular answer' => ['Obecní úřad najdete na adrese Těrlicko 6.', false];
        yield 'off-topic' => ['[OFFTOPIC]', false];
    }

    #[DataProvider('answers')]
    public function testMessageSavedEventFlagsHandoff(string $modelAnswer, bool $expectedHandoff): void
    {
        $client = static::createClient();
        static::getContainer()->set('openai.client', self::openAiMock($modelAnswer));

        $guestId = Uuid::uuid7();
        $client->getCookieJar()->set(new Cookie('ai_guest_id', $guestId->toString()));
        /** @var ConversationManager $conversationManager */
        $conversationManager = static::getContainer()->get(ConversationManager::class);
        $conversation = $conversationManager->startConversation($guestId);

        $client->request(
            'POST',
            sprintf('/chat/%s/messages', $conversation->getId()->toString()),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['message' => 'Kdy se opraví chodník Pod Lesem?'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();
        $saved = self::sseEvent($client->getInternalResponse()->getContent(), 'message_saved');
        self::assertIsString($saved['message_id'] ?? null);
        self::assertSame($expectedHandoff, $saved['handoff_available'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function sseEvent(string $body, string $event): array
    {
        $pattern = sprintf('/^event: %s\ndata: (.+)$/m', preg_quote($event, '/'));
        self::assertSame(1, preg_match($pattern, $body, $matches), $body);

        $data = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private static function openAiMock(string $modelAnswer): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use ($modelAnswer): MockResponse {
            $body = is_string($options['body'] ?? null) ? json_decode($options['body'], true) : null;
            $body = is_array($body) ? $body : [];

            if (str_ends_with($url, '/moderations')) {
                return new MockResponse(json_encode(['results' => [['flagged' => false, 'categories' => []]]], JSON_THROW_ON_ERROR));
            }

            if (str_ends_with($url, '/embeddings')) {
                $vector = array_fill(0, 1536, 0.0);
                $vector[0] = 1.0;

                return new MockResponse(json_encode([
                    'data' => [['embedding' => $vector]],
                    'model' => 'test-embedding',
                    'usage' => ['total_tokens' => 1],
                ], JSON_THROW_ON_ERROR));
            }

            if (($body['stream'] ?? false) === true) {
                $chunk = json_encode(['choices' => [['delta' => ['content' => $modelAnswer]]]], JSON_THROW_ON_ERROR);

                return new MockResponse("data: {$chunk}\n\ndata: [DONE]\n\n", [
                    'response_headers' => ['content-type' => 'text/event-stream'],
                ]);
            }

            // Query normalisation, conversation title
            return new MockResponse(json_encode(['choices' => [['message' => ['content' => 'chodník Pod Lesem oprava']]]], JSON_THROW_ON_ERROR));
        }, 'https://api.openai.test/v1/');
    }
}
