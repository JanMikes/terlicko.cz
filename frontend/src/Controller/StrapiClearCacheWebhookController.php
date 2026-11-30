<?php

declare(strict_types=1);

namespace Terlicko\Web\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Terlicko\Web\Services\Ai\AiReindexQueue;
use Terlicko\Web\Services\Strapi\StrapiApiClient;

/**
 * Strapi webhook (entry.* and media.* events): clears the Strapi response cache and, for
 * content that feeds the AI assistant, queues a re-index. Only a DB insert happens here -
 * the re-index itself runs in ai:ingest-pending (cron), never in the web request.
 */
final class StrapiClearCacheWebhookController extends AbstractController
{
    public function __construct(
        private readonly StrapiApiClient $strapiApiClient,
        private readonly AiReindexQueue $reindexQueue,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'STRAPI_WEBHOOK_TOKEN')]
        private readonly string $webhookToken,
    ) {}

    #[Route(path: '/webhook/strapi-clear-cache', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $headerToken = $request->headers->get('X-strapi-webhook-token');

        if ($headerToken !== $this->webhookToken) {
            return $this->json(['success' => false, 'error' => 'Invalid token'], 401);
        }

        $success = $this->strapiApiClient->clearCache();

        return $this->json(['success' => $success, 'ai_reindex' => $this->queueAiReindex($request)]);
    }

    /**
     * Never fails the webhook: a broken or unrelated payload, or a DB error, only means
     * the change reaches the AI index with the nightly full ingest instead.
     */
    private function queueAiReindex(Request $request): bool
    {
        try {
            $payload = json_decode($request->getContent(), true);
            $reindex = is_array($payload) ? AiReindexQueue::requestFromWebhook($payload) : null;

            if ($reindex === null) {
                return false;
            }

            $this->reindexQueue->schedule($reindex['source'], $reindex['reference'], $reindex['event']);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Could not queue AI re-index from Strapi webhook: ' . $e->getMessage(), ['exception' => $e]);

            return false;
        }
    }
}
