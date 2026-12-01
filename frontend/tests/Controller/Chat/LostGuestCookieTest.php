<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Controller\Chat;

use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Terlicko\Web\Services\Ai\ConversationManager;

/**
 * A browser that lost its ai_guest_id cookie but still has conversations in localStorage must
 * get answers the chat UI can recover from (start fresh + resend) — never a 400 error page.
 */
final class LostGuestCookieTest extends WebTestCase
{
    public function testSendWithoutCookieIsRecoverableConversationUnavailable(): void
    {
        $client = static::createClient();
        $client->request('POST', '/chat/' . Uuid::uuid7()->toString() . '/messages', server: ['CONTENT_TYPE' => 'application/json'], content: '{"message":"Kdy je sběr odpadu?"}');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'conversation_unavailable'], json_decode((string) $client->getResponse()->getContent(), true));
    }

    public function testSendToForeignConversationIsConversationUnavailable(): void
    {
        $client = static::createClient();
        $conversation = static::getContainer()->get(ConversationManager::class)->startConversation(Uuid::uuid7());
        $client->getCookieJar()->set(new Cookie('ai_guest_id', Uuid::uuid7()->toString()));

        $client->request('POST', '/chat/' . $conversation->getId()->toString() . '/messages', server: ['CONTENT_TYPE' => 'application/json'], content: '{"message":"Ahoj"}');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'conversation_unavailable'], json_decode((string) $client->getResponse()->getContent(), true));
    }

    public function testListWithoutCookieIsEmpty(): void
    {
        $client = static::createClient();
        $client->request('GET', '/chat/conversations');

        self::assertResponseIsSuccessful();
        self::assertSame('[]', $client->getResponse()->getContent());
    }

    public function testHistoryWithoutCookieIsNotFound(): void
    {
        $client = static::createClient();
        $client->request('GET', '/chat/' . Uuid::uuid7()->toString());

        self::assertResponseStatusCodeSame(404);
    }
}
