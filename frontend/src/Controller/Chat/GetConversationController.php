<?php

declare(strict_types=1);

namespace Terlicko\Web\Controller\Chat;

use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Terlicko\Web\Repository\AiHandoffRepository;
use Terlicko\Web\Services\Ai\ConversationManager;
use Terlicko\Web\Services\Ai\Handoff\HandoffConfig;
use Terlicko\Web\Services\Ai\Handoff\HandoffEligibility;

#[Route('/chat/{conversationId}', name: 'chat_get_conversation', methods: ['GET'], requirements: ['conversationId' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
final class GetConversationController extends AbstractController
{
    public function __construct(
        private readonly ConversationManager $conversationManager,
        private readonly HandoffConfig $handoffConfig,
        private readonly HandoffEligibility $handoffEligibility,
        private readonly AiHandoffRepository $handoffRepository,
    ) {
    }

    public function __invoke(Request $request, string $conversationId): Response
    {
        // Get guest ID
        $guestIdCookie = $request->cookies->get('ai_guest_id');
        if (!is_string($guestIdCookie) || !Uuid::isValid($guestIdCookie)) {
            // Cookie cleared but chip still in localStorage: the UI drops the chip on 404
            throw new NotFoundHttpException('Conversation not found');
        }
        $guestId = Uuid::fromString($guestIdCookie);

        // Get conversation
        if (!Uuid::isValid($conversationId)) {
            throw new BadRequestHttpException('Invalid conversation ID');
        }

        $conversation = $this->conversationManager->getConversation(
            Uuid::fromString($conversationId),
            $guestId
        );

        if ($conversation === null) {
            throw new NotFoundHttpException('Conversation not found');
        }

        $handoffEnabled = $this->handoffConfig->isEnabled();
        $handedOffMessageIds = $handoffEnabled ? $this->handoffRepository->findSentMessageIds($conversation) : [];

        // Build messages array
        $messages = [];
        foreach ($conversation->getMessages() as $message) {
            $messageData = [
                'id' => $message->getId()->toString(),
                'role' => $message->getRole(),
                'content' => $message->getContent(),
                'created_at' => $message->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];

            // Parse citations if present
            if ($message->getCitations() !== null) {
                $citations = json_decode($message->getCitations(), true);
                if ($citations !== null) {
                    $messageData['citations'] = $citations;
                }
            }

            // Offer to pass an unanswered question to the office: 'available', 'sent' or null
            if ($handoffEnabled && $message->isAssistantMessage()) {
                $messageData['handoff'] = match (true) {
                    isset($handedOffMessageIds[$message->getId()->toString()]) => 'sent',
                    $this->handoffEligibility->isEligible($message) => 'available',
                    default => null,
                };
            }

            $messages[] = $messageData;
        }

        return new JsonResponse([
            'conversation_id' => $conversation->getId()->toString(),
            'title' => $conversation->getTitle(),
            'is_active' => $conversation->isActive(),
            'started_at' => $conversation->getStartedAt()->format(\DateTimeInterface::ATOM),
            'messages' => $messages,
        ]);
    }
}
