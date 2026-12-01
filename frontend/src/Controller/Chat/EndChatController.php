<?php

declare(strict_types=1);

namespace Terlicko\Web\Controller\Chat;

use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Terlicko\Web\Services\Ai\ConversationManager;

#[Route('/chat/{conversationId}/end', name: 'chat_end', methods: ['POST'])]
final class EndChatController extends AbstractController
{
    public function __construct(
        private readonly ConversationManager $conversationManager,
    ) {
    }

    /**
     * Idempotent: the chat UI calls this when a citizen closes a conversation chip, also for
     * conversations that no longer exist for this browser (cleared/expired guest cookie,
     * stale localStorage). "Nothing to end" is 204, not a 4xx error (Sentry noise).
     */
    public function __invoke(Request $request, string $conversationId): Response
    {
        $guestIdCookie = $request->cookies->get('ai_guest_id');
        if (!is_string($guestIdCookie) || !Uuid::isValid($guestIdCookie) || !Uuid::isValid($conversationId)) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $conversation = $this->conversationManager->getConversation(
            Uuid::fromString($conversationId),
            Uuid::fromString($guestIdCookie),
        );

        if ($conversation === null) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        if ($conversation->isActive()) {
            $this->conversationManager->endConversation($conversation);
        }

        return new JsonResponse([
            'status' => 'ended',
            'message' => 'Konverzace byla ukončena.',
            'ended_at' => $conversation->getEndedAt()?->format(\DateTimeInterface::ATOM),
        ]);
    }
}
