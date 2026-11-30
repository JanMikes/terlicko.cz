<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Repository\AiEmbeddingRepository;
use Terlicko\Web\Services\Ai\EmbeddingService;
use Terlicko\Web\Services\Ai\ModelProfile;
use Terlicko\Web\Services\Ai\QueryNormalizerService;
use Terlicko\Web\Services\Ai\VectorSearchService;
use Terlicko\Web\Tests\InsertsAiChunks;

/**
 * Full retrieval path of a chat message (rewrite → both pipelines → RRF → threshold)
 * against the real database, with OpenAI faked.
 */
final class ChatRetrievalTest extends KernelTestCase
{
    use InsertsAiChunks;

    private const string REWRITTEN = 'Je skládka otevřená v sobotu?';

    public function testFollowUpIsSearchedAsRewrittenQuestionAndKeywordHitSurvives(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        /** @var AiEmbeddingRepository $repository */
        $repository = $container->get(AiEmbeddingRepository::class);

        $this->insertFillerChunks($connection, 110);
        $dump = $this->insertChunk($connection, 'Sběrný dvůr a skládka mají v sobotu otevřeno do 12 hodin.', 1, '{"type":"aktualita"}', 'aktualita');

        /** @var list<string> $embeddingInputs */
        $embeddingInputs = [];
        /** @var list<string> $chatInputs */
        $chatInputs = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$embeddingInputs, &$chatInputs): MockResponse {
            \assert(\is_string($options['body']));
            /** @var array{input?: string, messages?: list<array{role: string, content: string}>} $body */
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);

            if (str_ends_with($url, '/embeddings')) {
                $embeddingInputs[] = $body['input'] ?? '';

                return new MockResponse(json_encode([
                    'data' => [['embedding' => self::axisVector(0)]],
                    'model' => 'test-embedding',
                    'usage' => ['total_tokens' => 1],
                ], JSON_THROW_ON_ERROR));
            }

            $userContent = $body['messages'][1]['content'] ?? '';
            $chatInputs[] = $userContent;
            $answer = str_contains($userContent, 'POSLEDNÍ DOTAZ') ? self::REWRITTEN : 'skládka otevírací doba sobota Těrlicko';

            return new MockResponse(json_encode(['choices' => [['message' => ['content' => $answer]]]], JSON_THROW_ON_ERROR));
        });

        $profile = new ModelProfile('utility-model');
        $service = new VectorSearchService(
            $repository,
            new EmbeddingService($client, 'test-embedding'),
            new QueryNormalizerService($client, new ArrayAdapter(), $profile),
        );

        $history = [
            ['role' => 'user', 'content' => 'Kdy je otevřená skládka?'],
            ['role' => 'assistant', 'content' => 'Skládka je otevřená ve středu odpoledne.'],
        ];
        $search = $service->searchForChat('a v sobotu?', $history, 20);

        self::assertSame(self::REWRITTEN, $search['search_query']);
        // The normalizer and both embeddings work with the rewritten question, not the bare follow-up
        self::assertSame(self::REWRITTEN, $chatInputs[1]);
        self::assertCount(2, $embeddingInputs);
        self::assertStringContainsString('skládka', $embeddingInputs[0]);
        self::assertStringContainsString('skládka', $embeddingInputs[1]);

        $byId = array_column($search['results'], null, 'chunk_id');
        self::assertArrayHasKey($dump, $byId, 'far keyword hit survives the threshold');
        self::assertSame('{"type":"aktualita"}', $byId[$dump]['metadata']);
        self::assertLessThanOrEqual(20, count($search['results']));
    }

    public function testCuratedFaqAnswerOutranksASlightlyBetterPdfMatch(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        /** @var AiEmbeddingRepository $repository */
        $repository = $container->get(AiEmbeddingRepository::class);

        // The PDF matches better (closer vector, one more keyword), the FAQ answer is a close second
        $pdf = $this->insertChunk($connection, 'Místní poplatek ze psa je 300 Kč na rok.', 0, '{"type":"pdf"}', 'pdf');
        $faq = $this->insertChunk($connection, "Otázka: Kolik stojí poplatek za psa?\n\nOdpověď:\nZa prvního psa 300 Kč.", 1, '{"type":"faq"}', 'faq');

        $client = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/embeddings')) {
                return new MockResponse(json_encode([
                    'data' => [['embedding' => self::axisVector(0)]],
                    'model' => 'test-embedding',
                    'usage' => ['total_tokens' => 1],
                ], JSON_THROW_ON_ERROR));
            }

            return new MockResponse(json_encode(['choices' => [['message' => ['content' => 'poplatek psa rok']]]], JSON_THROW_ON_ERROR));
        });

        $service = new VectorSearchService(
            $repository,
            new EmbeddingService($client, 'test-embedding'),
            new QueryNormalizerService($client, new ArrayAdapter(), new ModelProfile('utility-model')),
        );

        $results = $service->searchForChat('poplatek psa rok', [], 20)['results'];

        self::assertSame([$faq, $pdf], array_slice(array_column($results, 'chunk_id'), 0, 2));
    }
}
