<?php

declare(strict_types=1);

namespace Terlicko\Web\ConsoleCommands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Terlicko\Web\Services\Ai\ContextBuilder;
use Terlicko\Web\Services\Ai\ModelProfile;
use Terlicko\Web\Services\Ai\OpenAiChatService;
use Terlicko\Web\Services\Ai\VectorSearchService;
use Terlicko\Web\Services\PrometheusTextfileWriter;
use Terlicko\Web\Value\Ai\EvalMetrics;

/**
 * Offline quality evaluation of the chatbot. READ-ONLY: writes nothing to the database.
 *
 * Runs each question through the production retrieval once, then answers it with every
 * --model given (same prompt, same context, same history), and optionally lets a --judge
 * model grade each answer against the retrieved context. Results go to a JSONL file.
 *
 * Input JSON: [{"id": "q1", "question": "…", "history": [{"role": "user|assistant", "content": "…"}]}]
 * Questions are citizens' messages: keep input and output files OUT of the repository.
 *
 * Without --model the configured chat model (AI_CHAT_MODEL / AI_CHAT_REASONING_EFFORT) is evaluated.
 * --metrics-file (needs --judge) writes a Prometheus textfile-collector file for the weekly
 * monitoring run; metric definitions are in EvalMetrics. The file is written ONLY when the run
 * completed with a usable share of graded answers (see --max-error-ratio): a crashed or broken
 * run leaves the previous file, so terlicko_ai_eval_last_success_timestamp_seconds goes stale.
 */
#[AsCommand(name: 'ai:eval', description: 'Compare chat models on a question set (read-only)')]
final class AiEvalCommand extends Command
{
    private const string JUDGE_PROMPT = <<<'PROMPT'
You grade answers of a Czech municipal chatbot (obec Těrlicko). The bot must answer ONLY from the
provided CONTEXT (excerpts of the municipality's documents), in correct Czech, concisely.
The bot's instructions also allow (count as grounded, never as errors): the municipal office phone
596 423 239 as a general referral, and stating that information is missing.
Given the conversation HISTORY, the QUESTION, the CONTEXT and the ANSWER, return JSON:
{
  "answerable_from_context": true|false,   // does the CONTEXT contain what is needed to answer?
  "refused": true|false,                   // did the bot say it has no information?
  "grounded": 0|1|2,                       // 2 = every factual claim is supported by CONTEXT, 0 = contains unsupported/invented facts
  "correct": 0|1|2,                        // 2 = fully answers the question correctly, 1 = partially, 0 = wrong or no answer
  "contextual": 0|1|2,                     // 2 = correctly uses HISTORY for follow-ups (or no history needed), 0 = ignores/misreads it
  "language": 0|1|2,                       // 2 = fluent correct Czech, 0 = garbled/broken words
  "clarifying": true|false,                // is the answer only a clarifying question back to the user?
  "errors": ["short description of each factual or language error"]
}
Be strict. Output JSON only.
PROMPT;

    public function __construct(
        private readonly VectorSearchService $vectorSearchService,
        private readonly ContextBuilder $contextBuilder,
        private readonly OpenAiChatService $chatService,
        #[Autowire(service: 'openai.client')]
        private readonly HttpClientInterface $openaiClient,
        #[Autowire(service: 'ai.model.chat')]
        private readonly ModelProfile $chatModel,
        private readonly PrometheusTextfileWriter $textfileWriter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('questions', InputArgument::REQUIRED, 'Path to questions JSON')
            ->addArgument('output', InputArgument::REQUIRED, 'Path to output JSONL')
            ->addOption('model', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Model to evaluate, "name" or "name@effort" (repeatable); default: the configured chat model', [])
            ->addOption('judge', 'j', InputOption::VALUE_REQUIRED, 'Judge model "name@effort"; omit to skip grading')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Only the first N questions')
            ->addOption('metrics-file', null, InputOption::VALUE_REQUIRED, 'Write Prometheus textfile metrics here when the run completes (needs --judge)')
            ->addOption('max-error-ratio', null, InputOption::VALUE_REQUIRED, 'Fail without writing metrics when a model has more failed questions than this share', '0.2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $startedAt = microtime(true);

        $questionsPath = $input->getArgument('questions');
        $outputPath = $input->getArgument('output');
        \assert(\is_string($questionsPath) && \is_string($outputPath));

        /** @var list<array{id: string, question: string, history?: list<array{role: string, content: string}>}> $questions */
        $questions = json_decode((string) file_get_contents($questionsPath), true, flags: JSON_THROW_ON_ERROR);
        $limit = $input->getOption('limit');
        if (is_numeric($limit)) {
            $questions = array_slice($questions, 0, (int) $limit);
        }

        /** @var list<string> $modelSpecs */
        $modelSpecs = $input->getOption('model');
        $models = $modelSpecs === [] ? [$this->chatModel] : array_map(self::profile(...), $modelSpecs);
        $judgeSpec = $input->getOption('judge');
        $judge = \is_string($judgeSpec) ? self::profile($judgeSpec) : null;

        $metricsFile = $input->getOption('metrics-file');
        $metricsFile = \is_string($metricsFile) && $metricsFile !== '' ? $metricsFile : null;
        $maxErrorRatio = $input->getOption('max-error-ratio');
        if ($metricsFile !== null && $judge === null) {
            $io->error('--metrics-file needs --judge (the metrics are computed from the judge verdicts)');

            return Command::INVALID;
        }
        if (!is_numeric($maxErrorRatio) || (float) $maxErrorRatio < 0 || (float) $maxErrorRatio > 1) {
            $io->error('--max-error-ratio must be a number between 0 and 1');

            return Command::INVALID;
        }
        $maxErrorRatio = (float) $maxErrorRatio;
        if ($questions === []) {
            $io->error('The question set is empty');

            return Command::INVALID;
        }

        /** @var array<string, list<array<mixed>>> $rowsByModel */
        $rowsByModel = [];

        $out = fopen($outputPath, 'w');
        \assert($out !== false);

        $io->progressStart(count($questions) * count($models));
        foreach ($questions as $q) {
            $history = $q['history'] ?? [];

            $retrievalStart = microtime(true);
            try {
                // Same retrieval call as SendMessageController (history rewrite + dual-query search)
                $search = $this->vectorSearchService->searchForChat($q['question'], $history, 20);
                /** @var array<array{chunk_id: string, document_id: string, content: string, source_url: string, title: string, document_type: string, metadata: string|null}> $results */
                $results = $search['results'];
                $context = $this->contextBuilder->buildContext($results);
            } catch (\Throwable $e) {
                // One failed search must not abort the whole run: it counts as an error for every model
                foreach ($models as $model) {
                    $row = ['id' => $q['id'], 'question' => $q['question'], 'model' => $model->label(), 'error' => 'retrieval: ' . $e->getMessage()];
                    fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
                    $rowsByModel[$model->label()][] = $row;
                    $io->progressAdvance();
                }

                continue;
            }
            $retrievalMs = (int) ((microtime(true) - $retrievalStart) * 1000);

            $messages = [...$history, ['role' => 'user', 'content' => $q['question']]];

            foreach ($models as $model) {
                $row = [
                    'id' => $q['id'],
                    'question' => $q['question'],
                    'history_turns' => count($history),
                    'search_query' => $search['search_query'],
                    'model' => $model->label(),
                    'retrieval_ms' => $retrievalMs,
                    'retrieved_chunks' => count($results),
                    'context_chars' => mb_strlen($context['context']),
                    'sources' => array_column($context['sources'], 'title'),
                ];

                try {
                    $start = microtime(true);
                    $answer = $this->chatService->withModel($model)->generateCompletion($messages, $context['context']);
                    $row['latency_ms'] = (int) ((microtime(true) - $start) * 1000);
                    $row['answer'] = $answer['content'];
                    $row['tokens'] = $answer['tokens'];

                    if ($judge !== null) {
                        $row['judge'] = $this->judge($judge, $history, $q['question'], $context['context'], $answer['content']);
                    }
                } catch (\Throwable $e) {
                    $row['error'] = $e->getMessage();
                }

                fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
                $rowsByModel[$model->label()][] = $row;
                $io->progressAdvance();
            }
        }
        $io->progressFinish();
        fclose($out);

        $io->success("Written to $outputPath");

        if ($judge === null) {
            return Command::SUCCESS;
        }

        $metrics = [];
        foreach ($rowsByModel as $label => $rows) {
            $metrics[] = EvalMetrics::fromRows($label, $rows);
        }
        $this->printSummary($io, $metrics);

        $failed = array_filter($metrics, static fn (EvalMetrics $m): bool => $m->judged === 0 || $m->errorRatio() > $maxErrorRatio);
        if ($failed !== []) {
            $io->error(sprintf(
                'Too many failed questions (%s) - over --max-error-ratio %s or nothing graded. %s',
                implode(', ', array_map(static fn (EvalMetrics $m): string => "{$m->model}: {$m->errors}/{$m->questions}", $failed)),
                $maxErrorRatio,
                $metricsFile !== null ? 'Metrics NOT written.' : '',
            ));

            return Command::FAILURE;
        }

        if ($metricsFile !== null) {
            $finishedAt = time();
            $this->textfileWriter->write($metricsFile, EvalMetrics::renderPrometheus($metrics, $finishedAt, round(microtime(true) - $startedAt, 3)));
            $io->success("Metrics written to $metricsFile");
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<EvalMetrics> $metrics
     */
    private function printSummary(SymfonyStyle $io, array $metrics): void
    {
        $pct = static fn (float $v): string => is_nan($v) ? 'n/a' : sprintf('%.1f %%', $v * 100);

        $io->table(
            ['Model', 'Questions', 'Errors', 'Graded', 'Answerable', 'Answer quality', 'Unsupported answers', 'Grounded', 'Refused when answerable'],
            array_map(static fn (EvalMetrics $m): array => [
                $m->model,
                $m->questions,
                $m->errors,
                $m->judged,
                $m->answerable,
                $pct($m->answerQuality),
                $pct($m->unsupportedAnswerRatio),
                $pct($m->groundedRatio),
                $pct($m->refusalWhenAnswerableRatio),
            ], $metrics),
        );
    }

    /**
     * @param list<array{role: string, content: string}> $history
     * @return array<string, mixed>
     */
    private function judge(ModelProfile $judge, array $history, string $question, string $context, string $answer): array
    {
        $historyText = implode("\n", array_map(static fn (array $m): string => strtoupper($m['role']) . ': ' . $m['content'], $history));

        $response = $this->openaiClient->request('POST', 'chat/completions', [
            'json' => [
                ...$judge->requestParams(800, 0.0),
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => self::JUDGE_PROMPT],
                    ['role' => 'user', 'content' => "HISTORY:\n" . ($historyText !== '' ? $historyText : '(none)')
                        . "\n\nQUESTION:\n$question\n\nCONTEXT:\n$context\n\nANSWER:\n$answer"],
                ],
            ],
        ]);

        /** @var array{choices: array<array{message: array{content: string|null}}>} $data */
        $data = $response->toArray();

        /** @var array<string, mixed> */
        return json_decode((string) ($data['choices'][0]['message']['content'] ?? ''), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function profile(string $spec): ModelProfile
    {
        $parts = explode('@', $spec, 2);

        return ModelProfile::fromEnv($parts[0], $parts[1] ?? '');
    }
}
