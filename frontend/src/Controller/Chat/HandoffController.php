<?php

declare(strict_types=1);

namespace Terlicko\Web\Controller\Chat;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Terlicko\Web\Entity\AiHandoff;
use Terlicko\Web\Entity\AiMessage;
use Terlicko\Web\Repository\AiHandoffRepository;
use Terlicko\Web\Services\Ai\ConversationManager;
use Terlicko\Web\Services\Ai\Handoff\HandoffConfig;
use Terlicko\Web\Services\Ai\Handoff\HandoffEligibility;
use Terlicko\Web\Services\Ai\Handoff\HandoffMailer;

/**
 * Passes a question Terka could not answer to the municipal office by e-mail –
 * only with the citizen's explicit consent and e-mail address. Idempotent per answer.
 */
#[Route('/chat/{conversationId}/handoff', name: 'chat_handoff', methods: ['POST'])]
final class HandoffController extends AbstractController
{
    private const int EMAIL_MAX_LENGTH = 254;
    private const int NOTE_MAX_LENGTH = 1000;
    private const string PENDING_TIMEOUT = '-5 minutes';

    public function __construct(
        private readonly HandoffConfig $config,
        private readonly ConversationManager $conversationManager,
        private readonly HandoffEligibility $eligibility,
        private readonly HandoffMailer $mailer,
        private readonly AiHandoffRepository $handoffRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $aiHandoffGuestLimiter,
        private readonly RateLimiterFactoryInterface $aiHandoffIpLimiter,
    ) {
    }

    public function __invoke(Request $request, string $conversationId): Response
    {
        if (!$this->config->isEnabled()) {
            throw new NotFoundHttpException('Hand-off is not enabled');
        }

        // Same guest-cookie ownership checks as the other chat endpoints
        $guestIdCookie = $request->cookies->get('ai_guest_id');
        if (!is_string($guestIdCookie) || !Uuid::isValid($guestIdCookie)) {
            throw new BadRequestHttpException('Missing or invalid guest ID');
        }
        $guestId = Uuid::fromString($guestIdCookie);

        if (!Uuid::isValid($conversationId)) {
            throw new BadRequestHttpException('Invalid conversation ID');
        }

        $conversation = $this->conversationManager->getConversation(Uuid::fromString($conversationId), $guestId);
        if ($conversation === null) {
            throw new NotFoundHttpException('Conversation not found');
        }

        // JSON only: a cross-site HTML form cannot send it without a CORS preflight
        if ($request->getContentTypeFormat() !== 'json') {
            return $this->error('invalid_request', 'Neplatný požadavek.', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->error('invalid_request', 'Neplatný požadavek.', Response::HTTP_BAD_REQUEST);
        }

        $messageId = $data['message_id'] ?? null;
        if (!is_string($messageId) || !Uuid::isValid($messageId)) {
            return $this->error('invalid_request', 'Neplatný požadavek.', Response::HTTP_BAD_REQUEST);
        }

        $message = $this->entityManager->getRepository(AiMessage::class)->find(Uuid::fromString($messageId));
        if ($message === null || $message->getConversation() !== $conversation) {
            throw new NotFoundHttpException('Message not found');
        }

        if (!$this->eligibility->isEligible($message)) {
            return $this->error('not_eligible', 'Tento dotaz nelze předat úřadu.', Response::HTTP_BAD_REQUEST);
        }

        $handoff = $this->handoffRepository->findByMessage($message);
        if ($handoff !== null && $handoff->isSent()) {
            return new JsonResponse(['status' => AiHandoff::STATUS_SENT, 'already_sent' => true]);
        }

        // Another request is sending it right now (a stale pending row from a crashed request may be retried)
        if (
            $handoff !== null
            && $handoff->getStatus() === AiHandoff::STATUS_PENDING
            && $handoff->getCreatedAt() > $this->clock->now()->modify(self::PENDING_TIMEOUT)
        ) {
            return $this->error('in_progress', 'Dotaz se již předává.', Response::HTTP_CONFLICT);
        }

        if (($data['consent'] ?? null) !== true) {
            return $this->error('consent_required', 'Pro předání dotazu je potřeba váš souhlas.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
        $emailViolations = $this->validator->validate($email, [
            new Assert\NotBlank(),
            new Assert\Length(max: self::EMAIL_MAX_LENGTH),
            // HTML5 mode requires a domain with a dot ("jan@example" is RFC-valid but useless here)
            new Assert\Email(mode: Assert\Email::VALIDATION_MODE_HTML5),
            new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT),
        ]);
        if (count($emailViolations) > 0) {
            return $this->error('invalid_email', 'Zadejte prosím platnou e-mailovou adresu.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $note = is_string($data['note'] ?? null) ? trim($data['note']) : '';
        if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            return $this->error('note_too_long', sprintf('Poznámka může mít nejvýše %d znaků.', self::NOTE_MAX_LENGTH), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Count only real send attempts (invalid input and repeats above do not use up the limit)
        $limiters = [
            $this->aiHandoffGuestLimiter->create($guestId->toString()),
            $this->aiHandoffIpLimiter->create($request->getClientIp() ?? 'unknown'),
        ];
        foreach ($limiters as $limiter) {
            if (!$limiter->consume(1)->isAccepted()) {
                return $this->error('rate_limit_exceeded', 'Dnes už jste předali několik dotazů. Zkuste to prosím zítra, nebo kontaktujte úřad přímo.', Response::HTTP_TOO_MANY_REQUESTS);
            }
        }

        $note = $note === '' ? null : $note;
        if ($handoff === null) {
            $handoff = new AiHandoff($message, $email, $note, $this->clock->now());
            $this->entityManager->persist($handoff);
        } else {
            $handoff->retry($email, $note);
        }

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // A parallel request for the same answer is being sent right now
            return $this->error('in_progress', 'Dotaz se již předává.', Response::HTTP_CONFLICT);
        }

        try {
            $this->mailer->send($handoff);
        } catch (\Throwable $exception) {
            // Any failure (SMTP, misconfigured sender, template) ends as `failed`, never stuck `pending`
            $handoff->markFailed();
            $this->entityManager->flush();
            $this->logger->error('AI hand-off e-mail could not be sent', [
                'handoff_id' => $handoff->getId()->toString(),
                'exception' => $exception,
            ]);

            return $this->error('send_failed', 'Dotaz se nepodařilo odeslat. Zkuste to prosím později.', Response::HTTP_BAD_GATEWAY);
        }

        $handoff->markSent($this->clock->now());
        $this->entityManager->flush();

        return new JsonResponse(['status' => AiHandoff::STATUS_SENT]);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status);
    }
}
