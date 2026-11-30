<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\ConsoleCommands;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Tests\InsertsAiChunks;

/**
 * Runs ai:eval end to end against a mocked OpenAI (embeddings, answers, judge).
 */
final class AiEvalCommandTest extends KernelTestCase
{
    use InsertsAiChunks;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/terlicko-eval-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/questions.json', json_encode([
            ['id' => 'q1', 'question' => 'Synthetic question one ' . bin2hex(random_bytes(4))],
            ['id' => 'q2', 'question' => 'Synthetic question two ' . bin2hex(random_bytes(4))],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testWritesMetricsForTheConfiguredChatModel(): void
    {
        $tester = $this->tester('{"answerable_from_context": true, "refused": false, "grounded": 2, "correct": 1, "contextual": 2, "language": 2, "clarifying": false, "errors": []}');

        $exit = $tester->execute($this->args());

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertStringContainsString('Answer quality', $tester->getDisplay());
        $metrics = (string) file_get_contents($this->dir . '/eval.prom');
        // No -m: the configured chat model (.env.test AI_CHAT_MODEL, no effort)
        self::assertStringContainsString("terlicko_ai_eval_answer_quality{model=\"gpt-4o-mini\"} 0.5\n", $metrics);
        self::assertStringContainsString("terlicko_ai_eval_questions_total{model=\"gpt-4o-mini\"} 2\n", $metrics);
        self::assertStringContainsString("terlicko_ai_eval_errors_total{model=\"gpt-4o-mini\"} 0\n", $metrics);
        self::assertCount(2, file($this->dir . '/out.jsonl') ?: []);
    }

    public function testFailsWithoutWritingMetricsWhenTheJudgeIsUnusable(): void
    {
        file_put_contents($this->dir . '/eval.prom', "previous\n");
        $tester = $this->tester('{"verdict": "looks fine"}');

        $exit = $tester->execute($this->args());

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Metrics NOT written', $tester->getDisplay());
        self::assertSame("previous\n", file_get_contents($this->dir . '/eval.prom'));
    }

    public function testMetricsFileNeedsJudge(): void
    {
        $tester = $this->tester('{}');

        self::assertSame(Command::INVALID, $tester->execute([
            'questions' => $this->dir . '/questions.json',
            'output' => $this->dir . '/out.jsonl',
            '--metrics-file' => $this->dir . '/eval.prom',
        ]));
    }

    /**
     * @return array<string, string>
     */
    private function args(): array
    {
        return [
            'questions' => $this->dir . '/questions.json',
            'output' => $this->dir . '/out.jsonl',
            '--judge' => 'judge-model@low',
            '--metrics-file' => $this->dir . '/eval.prom',
        ];
    }

    private function tester(string $judgeReply): CommandTester
    {
        $kernel = self::bootKernel();
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use ($judgeReply): MockResponse {
            if (str_ends_with($url, '/embeddings')) {
                return new MockResponse(json_encode([
                    'data' => [['embedding' => self::axisVector(0)]],
                    'model' => 'test-embedding',
                    'usage' => ['total_tokens' => 1],
                ], JSON_THROW_ON_ERROR));
            }

            \assert(\is_string($options['body']));
            $isJudge = str_contains($options['body'], '"response_format"');

            return new MockResponse(json_encode([
                'choices' => [['message' => ['content' => $isJudge ? $judgeReply : 'Synthetic answer']]],
                'model' => 'mock',
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ], JSON_THROW_ON_ERROR));
        });
        self::getContainer()->set('openai.client', $client);

        return new CommandTester((new Application($kernel))->find('ai:eval'));
    }
}
