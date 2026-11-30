<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Services\Ai\ModelProfile;
use Terlicko\Web\Services\Ai\OpenAiChatService;

final class OpenAiChatServiceTest extends TestCase
{
    private const string ANSWER = 'Doporučuji kontaktovat obecní úřad na telefonu 596 423 239.';

    /**
     * Network chunks never line up with SSE events. Every possible split point of the
     * stream must still produce the complete answer (regression: tokens were silently
     * dropped when a `data:` line was cut between two chunks).
     */
    public function testStreamingSurvivesEventsSplitAcrossNetworkChunks(): void
    {
        $sse = $this->sseBody(['Doporu', 'ču', 'ji', ' kont', 'akt', 'ovat obecní úřad na telefonu ', '596', ' 423', ' 239', '.']);

        for ($cut = 1; $cut < strlen($sse); $cut++) {
            $chunks = [substr($sse, 0, $cut), substr($sse, $cut)];

            self::assertSame(self::ANSWER, $this->stream($chunks), "Split at byte $cut");
        }
    }

    public function testStreamingSurvivesManyTinyChunks(): void
    {
        $sse = $this->sseBody(['Doporu', 'ču', 'ji', ' kont', 'akt', 'ovat obecní úřad na telefonu ', '596', ' 423', ' 239', '.']);

        self::assertSame(self::ANSWER, $this->stream(str_split($sse, 7)));
    }

    public function testStreamingHandlesCrlfLineEndings(): void
    {
        $sse = str_replace("\n", "\r\n", $this->sseBody(['Ahoj', ' světe']));

        self::assertSame('Ahoj světe', $this->stream(str_split($sse, 5)));
    }

    public function testStreamingFailsLoudlyOnHttpError(): void
    {
        $client = new MockHttpClient(new MockResponse('{"error":{"message":"Rate limit"}}', ['http_code' => 429]));
        $service = new OpenAiChatService($client, new ModelProfile('test-model'));

        $this->expectException(\Throwable::class);
        iterator_to_array($service->generateStreamingCompletion([['role' => 'user', 'content' => 'x']]), false);
    }

    /**
     * @param list<string> $chunks
     */
    private function stream(array $chunks): string
    {
        $client = new MockHttpClient(new MockResponse((static fn () => yield from $chunks)()));
        $service = new OpenAiChatService($client, new ModelProfile('test-model'));

        return implode('', iterator_to_array($service->generateStreamingCompletion([['role' => 'user', 'content' => 'x']]), false));
    }

    /**
     * @param list<string> $tokens
     */
    private function sseBody(array $tokens): string
    {
        $body = '';
        foreach ($tokens as $token) {
            $body .= 'data: ' . json_encode(['choices' => [['delta' => ['content' => $token]]]], JSON_THROW_ON_ERROR) . "\n\n";
        }

        return $body . "data: [DONE]\n\n";
    }
}
