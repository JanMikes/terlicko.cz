<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Terlicko\Web\Entity\AiConversation;
use Terlicko\Web\Entity\AiMessage;
use Terlicko\Web\Services\Ai\Handoff\HandoffEligibility;
use Terlicko\Web\Services\Ai\Handoff\HandoffMailer;
use Terlicko\Web\Services\Ai\OfftopicService;

final class HandoffEligibilityTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function noInfoAnswers(): iterable
    {
        yield 'prompt fallback' => ['K tomuto tématu nemám konkrétní informace. Doporučuji obrátit se na obecní úřad (tel. 596 423 239).'];
        yield 'capitalised paraphrase' => ['Bohužel NEMÁM K DISPOZICI informace o tomto tématu.'];
        yield 'not in sources' => ['V dostupných informacích není uvedeno, kdy se chodník opraví.'];
    }

    #[DataProvider('noInfoAnswers')]
    public function testNoInfoAnswerIsEligible(string $answer): void
    {
        self::assertTrue((new HandoffEligibility())->isEligible($this->answerTo('Kdy se opraví chodník?', $answer)));
    }

    public function testRegularAnswerIsNotEligible(): void
    {
        self::assertFalse((new HandoffEligibility())->isEligible(
            $this->answerTo('Kde je úřad?', 'Obecní úřad najdete na adrese Těrlicko 6.'),
        ));
    }

    public function testNoOfftopicReplyIsEligibleEvenWithoutMetadata(): void
    {
        $messages = (new \ReflectionClassConstant(OfftopicService::class, 'OFFTOPIC_MESSAGES'))->getValue();
        self::assertIsArray($messages);
        self::assertNotEmpty($messages);

        foreach ($messages as $message) {
            self::assertIsString($message);
            self::assertFalse(HandoffEligibility::isNoInfoAnswer($message), $message);
        }
    }

    public function testAnswerWithoutPrecedingQuestionIsNotEligible(): void
    {
        $conversation = new AiConversation(Uuid::uuid7());
        $answer = new AiMessage($conversation, 'assistant', 'K tomuto tématu nemám konkrétní informace.');
        $conversation->addMessage($answer);

        self::assertFalse((new HandoffEligibility())->isEligible($answer));
    }

    public function testContextIsMessagesBeforeTheQuestion(): void
    {
        $conversation = new AiConversation(Uuid::uuid7());
        $messages = [];
        for ($i = 1; $i <= 8; $i++) {
            $messages[] = new AiMessage($conversation, $i % 2 === 1 ? 'user' : 'assistant', 'Zpráva ' . $i);
        }
        $question = new AiMessage($conversation, 'user', 'Otázka');
        $answer = new AiMessage($conversation, 'assistant', 'K tomuto tématu nemám konkrétní informace.');
        $later = new AiMessage($conversation, 'user', 'Později');
        foreach ([...$messages, $question, $answer, $later] as $message) {
            $conversation->addMessage($message);
        }

        $eligibility = new HandoffEligibility();
        self::assertSame($question, $eligibility->findQuestion($answer));
        self::assertSame(
            ['Zpráva 3', 'Zpráva 4', 'Zpráva 5', 'Zpráva 6', 'Zpráva 7', 'Zpráva 8'],
            array_map(static fn (AiMessage $message): string => $message->getContent(), $eligibility->findContext($answer)),
        );
    }

    public function testSubjectIsSingleLineAndShortened(): void
    {
        self::assertSame('Dotaz z webu (asistentka Terka): Kdy je svoz odpadu?', HandoffMailer::subject("  Kdy je\r\nsvoz   odpadu?  "));

        $subject = HandoffMailer::subject('Chtěl bych se zeptat, kdy se bude opravovat chodník v ulici Pod Lesem a kdo bude opravu platit');
        self::assertSame('Dotaz z webu (asistentka Terka): Chtěl bych se zeptat, kdy se bude opravovat chodník v ulici…', $subject);
    }

    public function testAssistantMarkdownIsMadePlainForTheEmail(): void
    {
        self::assertSame(
            'Úřad najdete na adrese Těrlicko 6. Volejte 596 423 239.',
            HandoffMailer::plain('Úřad najdete na adrese **Těrlicko 6** [[1]]. Volejte 596 423 239.[[2]]'),
        );
    }

    private function answerTo(string $question, string $answer): AiMessage
    {
        $conversation = new AiConversation(Uuid::uuid7());
        $conversation->addMessage(new AiMessage($conversation, 'user', $question));
        $answerMessage = new AiMessage($conversation, 'assistant', $answer);
        $conversation->addMessage($answerMessage);

        return $answerMessage;
    }
}
