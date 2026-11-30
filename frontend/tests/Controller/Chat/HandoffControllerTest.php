<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Controller\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Email;
use Terlicko\Web\Entity\AiConversation;
use Terlicko\Web\Entity\AiHandoff;
use Terlicko\Web\Entity\AiMessage;
use Terlicko\Web\Repository\AiHandoffRepository;
use Terlicko\Web\Services\Ai\ConversationManager;
use Terlicko\Web\Services\Ai\Handoff\HandoffConfig;
use Terlicko\Web\Services\Ai\Handoff\HandoffEligibility;

final class HandoffControllerTest extends WebTestCase
{
    private const string NO_INFO_ANSWER = 'K tomuto tématu nemám konkrétní informace. Doporučuji obrátit se na obecní úřad (tel. 596 423 239).';
    private const string QUESTION = 'Kdy se bude opravovat chodník v ulici Pod Lesem a kdo to platí?';

    private KernelBrowser $client;
    private UuidInterface $guestId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Keep the kernel (in-memory rate limiter + identity map) across requests of one test
        $this->client->disableReboot();
        $this->guestId = Uuid::uuid7();
        $this->client->getCookieJar()->set(new Cookie('ai_guest_id', $this->guestId->toString()));
    }

    public function testHappyPathSendsEmailToOfficeWithReplyToCitizen(): void
    {
        $conversation = $this->createConversation();
        $this->conversationManager()->addMessage($conversation, 'user', 'Kde je obecní úřad?');
        $this->conversationManager()->addMessage($conversation, 'assistant', 'Obecní úřad najdete na adrese Těrlicko 6.');
        $answer = $this->addUnansweredQuestion($conversation, self::QUESTION . ' <script>x</script>');

        $this->postHandoff($conversation, [
            'message_id' => $answer->getId()->toString(),
            'email' => 'obcan@example.com',
            'consent' => true,
            'note' => 'Bydlím na čísle 12.',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'sent'], $this->responseData());

        self::assertEmailCount(1);
        self::assertQueuedEmailCount(0);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'urad@example.com');
        self::assertEmailAddressContains($email, 'From', 'noreply@example.com');
        self::assertEmailAddressContains($email, 'Reply-To', 'obcan@example.com');
        self::assertStringStartsWith('Dotaz z webu (asistentka Terka): Kdy se bude opravovat chodník', (string) $email->getSubject());

        self::assertEmailTextBodyContains($email, self::QUESTION);
        self::assertEmailTextBodyContains($email, self::NO_INFO_ANSWER);
        self::assertEmailTextBodyContains($email, 'Bydlím na čísle 12.');
        self::assertEmailTextBodyContains($email, 'Tazatel: Kde je obecní úřad?');
        self::assertEmailTextBodyContains($email, 'Terka: Obecní úřad najdete na adrese Těrlicko 6.');
        self::assertEmailTextBodyContains($email, 'souhlasil s předáním');
        self::assertEmailHtmlBodyContains($email, '&lt;script&gt;x&lt;/script&gt;');
        self::assertEmailHtmlBodyNotContains($email, '<script>x</script>');

        $handoff = $this->handoffRepository()->findByMessage($answer);
        self::assertNotNull($handoff);
        self::assertSame(AiHandoff::STATUS_SENT, $handoff->getStatus());
        self::assertSame('obcan@example.com', $handoff->getEmail());
        self::assertSame('Bydlím na čísle 12.', $handoff->getNote());
        self::assertTrue($conversation->getId()->equals($handoff->getConversation()->getId()));
        self::assertNotNull($handoff->getSentAt());
    }

    public function testRepeatedHandoffOfSameAnswerDoesNotSendAgain(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);
        $payload = ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true];

        $this->postHandoff($conversation, $payload);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);

        $this->postHandoff($conversation, $payload);
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'sent', 'already_sent' => true], $this->responseData());
        self::assertEmailCount(0);
        self::assertCount(1, $this->handoffRepository()->findAll());
    }

    public function testHandoffBeingSentIsNotSentTwice(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new AiHandoff($answer, 'obcan@example.com', null, new \DateTimeImmutable()));
        $entityManager->flush();

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(409);
        self::assertEmailCount(0);
    }

    public function testPurgingConversationDeletesItsHandoffIncludingEmail(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);
        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);
        self::assertResponseIsSuccessful();

        // Retention purge = plain SQL DELETE relying on the DB cascades
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM ai_handoffs WHERE conversation_id = ?', [$conversation->getId()->toString()]));
        $connection->executeStatement('DELETE FROM ai_conversations WHERE id = ?', [$conversation->getId()->toString()]);

        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM ai_handoffs WHERE email = ?', ['obcan@example.com']));
    }

    public function testStalePendingHandoffCanBeRetried(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new AiHandoff($answer, 'obcan@example.com', null, new \DateTimeImmutable('-1 hour')));
        $entityManager->flush();

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function missingConsentPayloads(): iterable
    {
        yield 'consent false' => [['consent' => false]];
        yield 'consent missing' => [[]];
        yield 'consent as string' => [['consent' => 'true']];
    }

    /**
     * @param array<string, mixed> $consent
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingConsentPayloads')]
    public function testConsentIsRequired(array $consent): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com'] + $consent);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('consent_required', $this->responseData()['error'] ?? null);
        self::assertEmailCount(0);
        self::assertNull($this->handoffRepository()->findByMessage($answer));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidEmails(): iterable
    {
        yield 'empty' => [''];
        yield 'no at sign' => ['obcan.example.com'];
        yield 'no domain' => ['obcan@'];
        yield 'no domain suffix' => ['obcan@example'];
        yield 'header injection' => ["obcan@example.com\r\nBcc: spam@example.com"];
        yield 'not a string' => [['obcan@example.com']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidEmails')]
    public function testInvalidEmailIsRejected(mixed $email): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => $email, 'consent' => true]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_email', $this->responseData()['error'] ?? null);
        self::assertEmailCount(0);
    }

    public function testOtherGuestCannotHandOffSomeoneElsesConversation(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        $this->client->getCookieJar()->set(new Cookie('ai_guest_id', Uuid::uuid7()->toString()));
        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(404);
        self::assertEmailCount(0);
    }

    public function testMissingGuestCookieIsRejected(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        $this->client->getCookieJar()->clear();
        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(400);
        self::assertEmailCount(0);
    }

    public function testMessageOfAnotherConversationIsNotFound(): void
    {
        $conversation = $this->createConversation();
        $otherConversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($otherConversation);

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(404);
        self::assertEmailCount(0);
    }

    public function testAnsweredQuestionCannotBeHandedOff(): void
    {
        $conversation = $this->createConversation();
        $this->conversationManager()->addMessage($conversation, 'user', 'Kde je obecní úřad?');
        $answer = $this->conversationManager()->addMessage($conversation, 'assistant', 'Obecní úřad najdete na adrese Těrlicko 6.');

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('not_eligible', $this->responseData()['error'] ?? null);
        self::assertEmailCount(0);
    }

    public function testOfftopicAnswerCannotBeHandedOff(): void
    {
        $conversation = $this->createConversation();
        $this->conversationManager()->addMessage($conversation, 'user', 'Jaké je hlavní město Francie?');
        // Even if an off-topic reply happened to contain a no-info phrase, the metadata tag wins
        $answer = $this->conversationManager()->addMessage($conversation, 'assistant', self::NO_INFO_ANSWER, null, HandoffEligibility::offtopicMetadata());

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(400);
        self::assertEmailCount(0);
    }

    public function testUserMessageCannotBeHandedOff(): void
    {
        $conversation = $this->createConversation();
        $question = $this->conversationManager()->addMessage($conversation, 'user', 'K tomuto tématu nemám konkrétní informace');

        $this->postHandoff($conversation, ['message_id' => $question->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(400);
        self::assertEmailCount(0);
    }

    public function testNonJsonRequestIsRejected(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        $this->client->request('POST', sprintf('/chat/%s/handoff', $conversation->getId()->toString()), [
            'message_id' => $answer->getId()->toString(),
            'email' => 'obcan@example.com',
            'consent' => '1',
        ]);

        self::assertResponseStatusCodeSame(415);
        self::assertEmailCount(0);
    }

    public function testGuestCanHandOffAtMostThreeQuestionsPerDay(): void
    {
        $conversation = $this->createConversation();

        for ($i = 1; $i <= 3; $i++) {
            $answer = $this->addUnansweredQuestion($conversation, sprintf('Otázka číslo %d?', $i));
            $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);
            self::assertResponseIsSuccessful();
        }

        $answer = $this->addUnansweredQuestion($conversation, 'Otázka číslo 4?');
        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('rate_limit_exceeded', $this->responseData()['error'] ?? null);
        self::assertEmailCount(0);
        self::assertNull($this->handoffRepository()->findByMessage($answer));
    }

    public function testInvalidRequestsDoNotUseUpTheRateLimit(): void
    {
        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        for ($i = 0; $i < 5; $i++) {
            $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'neplatny', 'consent' => true]);
            self::assertResponseStatusCodeSame(422);
        }

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
    }

    public function testConversationHistoryTellsWhichAnswersCanBeHandedOff(): void
    {
        $conversation = $this->createConversation();
        $this->conversationManager()->addMessage($conversation, 'user', 'Kde je obecní úřad?');
        $answered = $this->conversationManager()->addMessage($conversation, 'assistant', 'Obecní úřad najdete na adrese Těrlicko 6.');
        $unanswered = $this->addUnansweredQuestion($conversation);

        $this->client->request('GET', sprintf('/chat/%s', $conversation->getId()->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame([
            $answered->getId()->toString() => null,
            $unanswered->getId()->toString() => 'available',
        ], $this->handoffStates());

        $this->postHandoff($conversation, ['message_id' => $unanswered->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/chat/%s', $conversation->getId()->toString()));
        self::assertSame('sent', $this->handoffStates()[$unanswered->getId()->toString()]);
    }

    public function testFeatureIsDisabledWithoutRecipient(): void
    {
        static::getContainer()->set(HandoffConfig::class, new HandoffConfig('', 'noreply@example.com'));

        $conversation = $this->createConversation();
        $answer = $this->addUnansweredQuestion($conversation);

        $this->postHandoff($conversation, ['message_id' => $answer->getId()->toString(), 'email' => 'obcan@example.com', 'consent' => true]);
        self::assertResponseStatusCodeSame(404);
        self::assertEmailCount(0);

        // The chat history does not offer it either
        $this->client->request('GET', sprintf('/chat/%s', $conversation->getId()->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->handoffStates());

        // …and the widget tells the UI it is off
        self::assertStringContainsString('data-chat-handoff-enabled-value="false"', $this->renderChatWidget());
    }

    public function testWidgetTellsUiThatHandoffIsEnabled(): void
    {
        $html = $this->renderChatWidget();

        self::assertStringContainsString('data-chat-handoff-enabled-value="true"', $html);
        self::assertStringContainsString('data-chat-privacy-url-value="/zasady-cookies"', $html);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postHandoff(AiConversation $conversation, array $payload): void
    {
        $this->client->request(
            'POST',
            sprintf('/chat/%s/handoff', $conversation->getId()->toString()),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function responseData(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return array<string, string|null> assistant message id => handoff state
     */
    private function handoffStates(): array
    {
        $messages = $this->responseData()['messages'] ?? null;
        self::assertIsArray($messages);

        $states = [];
        foreach ($messages as $message) {
            self::assertIsArray($message);
            if (array_key_exists('handoff', $message)) {
                self::assertIsString($message['id']);
                self::assertTrue($message['handoff'] === null || is_string($message['handoff']));
                $states[$message['id']] = $message['handoff'];
            }
        }

        return $states;
    }

    private function renderChatWidget(): string
    {
        $twig = static::getContainer()->get('twig');

        return $twig->createTemplate('{{ component("ChatWidget") }}')->render();
    }

    private function createConversation(): AiConversation
    {
        return $this->conversationManager()->startConversation($this->guestId);
    }

    private function addUnansweredQuestion(AiConversation $conversation, string $question = self::QUESTION): AiMessage
    {
        // Each request resets the entity manager, so re-load the (possibly detached) conversation
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $conversation = $entityManager->find(AiConversation::class, $conversation->getId());
        self::assertNotNull($conversation);

        $this->conversationManager()->addMessage($conversation, 'user', $question);

        return $this->conversationManager()->addMessage($conversation, 'assistant', self::NO_INFO_ANSWER);
    }

    private function conversationManager(): ConversationManager
    {
        $manager = static::getContainer()->get(ConversationManager::class);

        return $manager;
    }

    private function handoffRepository(): AiHandoffRepository
    {
        $repository = static::getContainer()->get(AiHandoffRepository::class);

        return $repository;
    }
}
