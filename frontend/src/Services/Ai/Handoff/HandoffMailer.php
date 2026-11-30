<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai\Handoff;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Terlicko\Web\Entity\AiHandoff;
use Twig\Environment;

/**
 * E-mails an unanswered question to the municipal office. Reply-To is the citizen,
 * so the office simply answers the e-mail. Sent synchronously (see config/packages/mailer.php).
 */
readonly final class HandoffMailer
{
    private const int SUBJECT_QUESTION_LENGTH = 60;

    public function __construct(
        private MailerInterface $mailer,
        private Environment $twig,
        private HandoffConfig $config,
        private HandoffEligibility $eligibility,
    ) {
    }

    /**
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
     */
    public function send(AiHandoff $handoff): void
    {
        $answer = $handoff->getMessage();
        $question = $this->eligibility->findQuestion($answer);
        $questionText = $question?->getContent() ?? '';

        $templateData = [
            'question' => $questionText,
            'answer' => self::plain($answer->getContent()),
            'note' => $handoff->getNote(),
            'citizen_email' => $handoff->getEmail(),
            'context' => array_map(
                static fn ($message): array => ['role' => $message->getRole(), 'content' => self::plain($message->getContent())],
                $this->eligibility->findContext($answer),
            ),
            'asked_at' => $question?->getCreatedAt() ?? $answer->getCreatedAt(),
            'handed_off_at' => $handoff->getCreatedAt(),
        ];

        $email = (new Email())
            ->from(Address::create($this->config->getSender()))
            ->to(Address::create($this->config->getRecipient()))
            ->replyTo(new Address($handoff->getEmail()))
            ->subject(self::subject($questionText))
            ->text($this->twig->render('emails/ai_handoff.txt.twig', $templateData))
            ->html($this->twig->render('emails/ai_handoff.html.twig', $templateData));

        $this->mailer->send($email);
    }

    /**
     * Terka's answers are markdown with [[n]] source markers: keep the text readable in the e-mail.
     */
    public static function plain(string $content): string
    {
        $content = (string) preg_replace('/\s?\[\[\d+\]\]/u', '', $content);

        return str_replace(['**', '__'], '', $content);
    }

    public static function subject(string $question): string
    {
        $question = trim((string) preg_replace('/\s+/u', ' ', $question));

        if (mb_strlen($question) > self::SUBJECT_QUESTION_LENGTH) {
            $cut = mb_substr($question, 0, self::SUBJECT_QUESTION_LENGTH);
            $lastSpace = mb_strrpos($cut, ' ');
            $question = rtrim($lastSpace !== false && $lastSpace > 20 ? mb_substr($cut, 0, $lastSpace) : $cut, ' ,.;:!?') . '…';
        }

        return 'Dotaz z webu (asistentka Terka): ' . $question;
    }
}
