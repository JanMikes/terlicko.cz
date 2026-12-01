<?php

declare(strict_types=1);

namespace Terlicko\Web\Controller\Chat;

use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Terlicko\Web\Services\Ai\CitationFormatter;
use Terlicko\Web\Services\Ai\ContextBuilder;
use Terlicko\Web\Services\Ai\ConversationManager;
use Terlicko\Web\Services\Ai\ConversationTitleGenerator;
use Terlicko\Web\Services\Ai\Handoff\HandoffConfig;
use Terlicko\Web\Services\Ai\Handoff\HandoffEligibility;
use Terlicko\Web\Services\Ai\ModerationService;
use Terlicko\Web\Services\Ai\OfftopicService;
use Terlicko\Web\Services\Ai\OpenAiChatService;
use Terlicko\Web\Services\Ai\VectorSearchService;

#[Route('/chat/{conversationId}/messages', name: 'chat_send_message', methods: ['POST'])]
final class SendMessageController extends AbstractController
{
    public function __construct(
        private readonly ConversationManager $conversationManager,
        private readonly ModerationService $moderationService,
        private readonly OfftopicService $offtopicService,
        private readonly VectorSearchService $vectorSearchService,
        private readonly ContextBuilder $contextBuilder,
        private readonly OpenAiChatService $openAiChatService,
        private readonly CitationFormatter $citationFormatter,
        private readonly ConversationTitleGenerator $titleGenerator,
        private readonly RateLimiterFactoryInterface $aiChatMessagesLimiter,
        private readonly RateLimiterFactoryInterface $aiChatDailyLimiter,
        private readonly HandoffConfig $handoffConfig,
        private readonly HandoffEligibility $handoffEligibility,
    ) {
    }

    public function __invoke(Request $request, string $conversationId): Response
    {
        // Get guest ID
        $guestIdCookie = $request->cookies->get('ai_guest_id');
        if (!is_string($guestIdCookie) || !Uuid::isValid($guestIdCookie)) {
            // Browser lost the cookie but still has the conversation in localStorage:
            // the UI starts a fresh conversation and resends (not an application error)
            return self::conversationUnavailable();
        }
        $guestId = Uuid::fromString($guestIdCookie);

        // Check rate limits
        $messagesLimiter = $this->aiChatMessagesLimiter->create($guestId->toString());
        if (!$messagesLimiter->consume(1)->isAccepted()) {
            throw new TooManyRequestsHttpException(
                $messagesLimiter->consume(0)->getRetryAfter()->getTimestamp(),
                'Příliš mnoho zpráv. Zkuste to prosím za chvíli.'
            );
        }

        $dailyLimiter = $this->aiChatDailyLimiter->create($guestId->toString());
        if (!$dailyLimiter->consume(1)->isAccepted()) {
            throw new TooManyRequestsHttpException(
                null,
                'Dosáhli jste denního limitu zpráv.'
            );
        }

        // Get conversation
        if (!Uuid::isValid($conversationId)) {
            throw new BadRequestHttpException('Invalid conversation ID');
        }

        $conversation = $this->conversationManager->getConversation(
            Uuid::fromString($conversationId),
            $guestId
        );

        if ($conversation === null || !$conversation->isActive()) {
            return self::conversationUnavailable();
        }

        // Get user message
        /** @var array{message?: string} $data */
        $data = json_decode($request->getContent(), true);
        $userMessage = $data['message'] ?? '';

        if (trim($userMessage) === '') {
            throw new BadRequestHttpException('Message cannot be empty');
        }

        // Check if user is blocked due to repeated violations
        if ($conversation->isModerationBlocked()) {
            return $this->json([
                'error' => 'moderation_blocked',
                'message' => $this->moderationService->getRandomCooldownMessage(),
                'blocked_until' => $conversation->getModerationBlockedUntil()?->getTimestamp(),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Check if blocked from too many off-topic questions
        if ($this->offtopicService->isBlocked($guestId)) {
            return $this->json([
                'error' => 'offtopic_blocked',
                'message' => $this->offtopicService->getRandomBlockedMessage(),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Moderate input
        if ($this->moderationService->shouldBlock($userMessage)) {
            $conversation->incrementModerationStrikes();

            if ($conversation->getModerationStrikes() >= $this->moderationService->getMaxStrikes()) {
                $blockedUntil = new \DateTimeImmutable(
                    sprintf('+%d minutes', $this->moderationService->getCooldownMinutes())
                );
                $conversation->blockModerationUntil($blockedUntil);
                $this->conversationManager->flush();

                return $this->json([
                    'error' => 'moderation_blocked',
                    'message' => $this->moderationService->getRandomCooldownMessage(),
                    'blocked_until' => $blockedUntil->getTimestamp(),
                ], Response::HTTP_BAD_REQUEST);
            }

            $this->conversationManager->flush();

            return $this->json([
                'error' => 'message_flagged',
                'message' => 'Vaše zpráva byla označena jako nevhodná.',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Prior conversation (read BEFORE saving, so the current message is not in it)
        $priorHistory = $this->conversationManager->getConversationHistory($conversation, 7);

        // Save user message
        $this->conversationManager->addMessage($conversation, 'user', $userMessage);

        // Search for relevant context; follow-ups are rewritten into a standalone question first
        $search = $this->vectorSearchService->searchForChat($userMessage, $priorHistory, 20);
        /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null}> $searchResults */
        $searchResults = $search['results'];
        $contextData = $this->contextBuilder->buildContext($searchResults);

        // The model sees the last 8 messages, each exactly once (7 prior + the current one)
        $history = [...$priorHistory, ['role' => 'user', 'content' => $userMessage]];

        // Stream response
        $response = new StreamedResponse();
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');

        $conversationManager = $this->conversationManager;
        $openAiChatService = $this->openAiChatService;
        $citationFormatter = $this->citationFormatter;
        $offtopicService = $this->offtopicService;
        $titleGenerator = $this->titleGenerator;
        $handoffEnabled = $this->handoffConfig->isEnabled();
        $handoffEligibility = $this->handoffEligibility;
        $needsTitle = $conversation->getTitle() === null;

        $response->setCallback(function () use (
            $conversationManager,
            $openAiChatService,
            $citationFormatter,
            $offtopicService,
            $titleGenerator,
            $conversation,
            $history,
            $contextData,
            $guestId,
            $userMessage,
            $needsTitle,
            $handoffEnabled,
            $handoffEligibility
        ) {
            $fullResponse = '';

            try {
                // First, collect the full AI response (buffer it)
                foreach ($openAiChatService->generateStreamingCompletion($history, $contextData['context']) as $chunk) {
                    $fullResponse .= $chunk;
                }

                // Check if response is off-topic marker
                $isOfftopic = $offtopicService->isOfftopicResponse($fullResponse);

                if ($isOfftopic) {
                    // Replace marker with random message and record violation
                    $fullResponse = $offtopicService->getRandomOfftopicMessage();
                    $offtopicService->recordViolation($guestId, $userMessage);

                    // Don't send sources for off-topic responses
                } else {
                    // Send sources for normal responses
                    if (!empty($contextData['sources'])) {
                        $sourcesData = $citationFormatter->formatForApi($contextData['sources']);
                        echo "event: sources\n";
                        echo 'data: ' . json_encode($sourcesData) . "\n\n";
                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                        flush();
                    }
                }

                // Send the full response as a single message
                echo "event: message\n";
                echo 'data: ' . json_encode(['content' => $fullResponse]) . "\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();

                // Save assistant message (don't save off-topic marker, save the replacement)
                $citations = (!$isOfftopic && !empty($contextData['sources']))
                    ? $citationFormatter->formatAsJson($contextData['sources'])
                    : null;

                $assistantMessage = $conversationManager->addMessage(
                    $conversation,
                    'assistant',
                    $fullResponse,
                    $citations,
                    $isOfftopic ? HandoffEligibility::offtopicMetadata() : null,
                );

                // Send message ID for feedback functionality (+ whether to offer passing it to the office)
                echo "event: message_saved\n";
                echo 'data: ' . json_encode([
                    'message_id' => $assistantMessage->getId()->toString(),
                    'handoff_available' => $handoffEnabled && $handoffEligibility->isEligible($assistantMessage),
                ]) . "\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();

                // Generate title for first message exchange
                if ($needsTitle && !$isOfftopic) {
                    try {
                        $title = $titleGenerator->generateAndSaveTitle($conversation, $userMessage);
                        echo "event: title_update\n";
                        echo 'data: ' . json_encode(['title' => $title, 'conversation_id' => $conversation->getId()->toString()]) . "\n\n";
                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                        flush();
                    } catch (\Throwable $e) {
                        error_log('Title generation error: ' . $e->getMessage());
                    }
                }

                // Send done event
                echo "event: done\n";
                echo "data: {\"status\":\"complete\"}\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            } catch (\Throwable $e) {
                error_log('Chat error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                echo "event: error\n";
                echo 'data: ' . json_encode(['error' => 'Nastala chyba při generování odpovědi.']) . "\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        });

        return $response;
    }

    private static function conversationUnavailable(): JsonResponse
    {
        return new JsonResponse(['error' => 'conversation_unavailable'], Response::HTTP_NOT_FOUND);
    }
}
