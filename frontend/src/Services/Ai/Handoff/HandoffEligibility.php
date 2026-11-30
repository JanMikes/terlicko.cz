<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai\Handoff;

use Terlicko\Web\Entity\AiMessage;

/**
 * Decides whether an assistant answer is a "I don't have this information" answer,
 * for which the chat offers to pass the question to the municipal office.
 *
 * The single source of truth: the UI only shows the offer when the backend flags the
 * message, and the hand-off endpoint re-checks it. Off-topic replies (tagged in the
 * message metadata) and moderation replies (never saved with an ID) are never eligible.
 */
readonly final class HandoffEligibility
{
    public const string OFFTOPIC_METADATA_KEY = 'offtopic';

    /**
     * Phrases of answers where Terka lacks the information. The system prompt makes her say
     * "K tomuto tématu nemám konkrétní informace."; the rest catch paraphrases.
     * Deliberately NOT the decline phrases ("mohu odpovídat pouze…", "nemohu odpovědět") –
     * those come from off-topic questions, which the office should not receive.
     */
    private const array NO_INFO_PHRASES = [
        'nemám konkrétní informace',
        'nemám k dispozici',
        'v dostupných informacích není',
        'nemám informaci',
        'informaci nemám',
        'tuto informaci bohužel',
        'nemám dostatek informací',
        'nemám žádné informace',
    ];

    /**
     * How many messages before the question are put into the e-mail as context.
     */
    private const int CONTEXT_MESSAGES = 6;

    public function isEligible(AiMessage $message): bool
    {
        if (!$message->isAssistantMessage() || $this->isOfftopic($message)) {
            return false;
        }

        return self::isNoInfoAnswer($message->getContent())
            && $this->findQuestion($message) !== null;
    }

    public static function isNoInfoAnswer(string $content): bool
    {
        $content = mb_strtolower($content);

        foreach (self::NO_INFO_PHRASES as $phrase) {
            if (str_contains($content, $phrase)) {
                return true;
            }
        }

        return false;
    }

    public static function offtopicMetadata(): string
    {
        return json_encode([self::OFFTOPIC_METADATA_KEY => true], JSON_THROW_ON_ERROR);
    }

    /**
     * The citizen's question = the user message right before the answer.
     */
    public function findQuestion(AiMessage $answer): ?AiMessage
    {
        $previous = $this->messagesBefore($answer);
        $last = end($previous);

        return ($last !== false && $last->isUserMessage()) ? $last : null;
    }

    /**
     * A few messages before the question, oldest first, for the office's context.
     *
     * @return list<AiMessage>
     */
    public function findContext(AiMessage $answer): array
    {
        $previous = $this->messagesBefore($answer);
        array_pop($previous); // the question itself

        return array_slice($previous, -self::CONTEXT_MESSAGES);
    }

    /**
     * @return list<AiMessage>
     */
    private function messagesBefore(AiMessage $answer): array
    {
        $before = [];

        foreach ($answer->getConversation()->getMessages() as $message) {
            if ($message === $answer) {
                return $before;
            }

            $before[] = $message;
        }

        // The answer is not part of its conversation's (loaded) messages
        return [];
    }

    private function isOfftopic(AiMessage $message): bool
    {
        $metadata = $message->getMetadata();
        if ($metadata === null) {
            return false;
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) && ($decoded[self::OFFTOPIC_METADATA_KEY] ?? false) === true;
    }
}
