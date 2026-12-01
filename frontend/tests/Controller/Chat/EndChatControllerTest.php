<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Controller\Chat;

use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Terlicko\Web\Repository\AiConversationRepository;
use Terlicko\Web\Services\Ai\ConversationManager;

final class EndChatControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    public function testEndsOwnConversationAndIsIdempotent(): void
    {
        $guestId = Uuid::uuid7();
        $manager = static::getContainer()->get(ConversationManager::class);
        $conversation = $manager->startConversation($guestId);
        $this->client->getCookieJar()->set(new Cookie('ai_guest_id', $guestId->toString()));

        $this->client->request('POST', '/chat/' . $conversation->getId()->toString() . '/end');
        self::assertResponseIsSuccessful();

        $repository = static::getContainer()->get(AiConversationRepository::class);
        $ended = $repository->findByIdAndGuestId($conversation->getId(), $guestId);
        self::assertNotNull($ended);
        self::assertFalse($ended->isActive());
        $endedAt = $ended->getEndedAt()?->format('Y-m-d H:i:s');
        self::assertNotNull($endedAt);

        $this->client->request('POST', '/chat/' . $conversation->getId()->toString() . '/end');
        self::assertResponseIsSuccessful();
        self::assertSame($endedAt, $repository->findByIdAndGuestId($conversation->getId(), $guestId)?->getEndedAt()?->format('Y-m-d H:i:s'));
    }

    public function testMissingCookieIsNoContentNotAnError(): void
    {
        $this->client->request('POST', '/chat/' . Uuid::uuid7()->toString() . '/end');

        self::assertResponseStatusCodeSame(204);
    }

    public function testForeignOrUnknownConversationIsNoContentAndUntouched(): void
    {
        $owner = Uuid::uuid7();
        $conversation = static::getContainer()->get(ConversationManager::class)->startConversation($owner);
        $this->client->getCookieJar()->set(new Cookie('ai_guest_id', Uuid::uuid7()->toString()));

        $this->client->request('POST', '/chat/' . $conversation->getId()->toString() . '/end');
        self::assertResponseStatusCodeSame(204);

        $this->client->request('POST', '/chat/not-a-uuid/end');
        self::assertResponseStatusCodeSame(204);

        $repository = static::getContainer()->get(AiConversationRepository::class);
        self::assertTrue($repository->findByIdAndGuestId($conversation->getId(), $owner)?->isActive());
    }
}
