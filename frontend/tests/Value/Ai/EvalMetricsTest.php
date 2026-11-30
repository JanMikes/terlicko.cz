<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Value\Ai;

use PHPUnit\Framework\TestCase;
use Terlicko\Web\Value\Ai\EvalJudgement;
use Terlicko\Web\Value\Ai\EvalMetrics;

final class EvalMetricsTest extends TestCase
{
    public function testComputesAllRatios(): void
    {
        $metrics = EvalMetrics::fromRows('gpt-x@low', [
            // answerable: full, partial, wrong, refused (correct 0)
            self::row(true, false, 2, 2),
            self::row(true, false, 2, 1),
            self::row(true, false, 1, 0),
            self::row(true, true, 2, 0),
            // answerable: complete answer that also notes a missing detail -> judge says refused, not a miss
            self::row(true, true, 2, 2),
            // not answerable: correct refusal, unsupported claim, grounded referral, clarifying question
            self::row(false, true, 2, 2),
            self::row(false, false, 0, 0),
            self::row(false, false, 2, 1),
            self::row(false, false, 1, 1, clarifying: true),
            // errors: API error, broken judge payload, missing judge
            ['error' => 'timeout'],
            ['judge' => ['answerable_from_context' => true, 'refused' => false, 'grounded' => 5, 'correct' => 2]],
            ['answer' => 'no judge'],
        ]);

        self::assertSame('gpt-x@low', $metrics->model);
        self::assertSame(12, $metrics->questions);
        self::assertSame(3, $metrics->errors);
        self::assertSame(9, $metrics->judged);
        self::assertSame(5, $metrics->answerable);
        // (2 + 1 + 0 + 0 + 2) / (2 * 5)
        self::assertEqualsWithDelta(5 / 10, $metrics->answerQuality, 1e-9);
        // only the grounded=0 non-refusal on an unanswerable question, over all 9 graded
        self::assertEqualsWithDelta(1 / 9, $metrics->unsupportedAnswerRatio, 1e-9);
        // grounded=2: rows 1, 2, 4, 5, 6, 8
        self::assertEqualsWithDelta(6 / 9, $metrics->groundedRatio, 1e-9);
        // only the refusal with correct 0 counts, not the complete answer with a caveat
        self::assertEqualsWithDelta(1 / 5, $metrics->refusalWhenAnswerableRatio, 1e-9);
        self::assertEqualsWithDelta(3 / 12, $metrics->errorRatio(), 1e-9);
    }

    public function testEmptyDenominatorIsNanNotZero(): void
    {
        $metrics = EvalMetrics::fromRows('m', [self::row(false, true, 2, 2)]);

        self::assertNan($metrics->answerQuality);
        self::assertNan($metrics->refusalWhenAnswerableRatio);
        self::assertSame(0.0, $metrics->unsupportedAnswerRatio);

        $nothing = EvalMetrics::fromRows('m', [['error' => 'x']]);
        self::assertSame(0, $nothing->judged);
        self::assertNan($nothing->groundedRatio);
        self::assertSame(1.0, $nothing->errorRatio());
    }

    public function testJudgementCoercion(): void
    {
        $judgement = EvalJudgement::fromArray(['answerable_from_context' => 'true', 'refused' => 0, 'grounded' => '2', 'correct' => 1.0]);
        self::assertNotNull($judgement);
        self::assertTrue($judgement->answerableFromContext);
        self::assertFalse($judgement->refused);
        self::assertSame(2, $judgement->grounded);
        self::assertSame(1, $judgement->correct);
        self::assertFalse($judgement->clarifying);

        self::assertNull(EvalJudgement::fromArray(['answerable_from_context' => true, 'refused' => false, 'grounded' => 2]));
        self::assertNull(EvalJudgement::fromArray(['answerable_from_context' => 'maybe', 'refused' => false, 'grounded' => 2, 'correct' => 2]));
        self::assertNull(EvalJudgement::fromArray(['answerable_from_context' => true, 'refused' => false, 'grounded' => -1, 'correct' => 2]));
        self::assertNull(EvalJudgement::fromArray('{"not": "decoded"}'));
    }

    public function testPrometheusTextfileFormat(): void
    {
        $text = EvalMetrics::renderPrometheus(
            [
                EvalMetrics::fromRows('gpt-x@low', [self::row(true, false, 2, 2), self::row(true, false, 2, 1), ['error' => 'x']]),
                EvalMetrics::fromRows('we"ird\\model', [self::row(false, false, 2, 2)]),
            ],
            1764460800,
            125.5,
        );

        $expected = <<<'PROM'
# HELP terlicko_ai_eval_answer_quality Answer quality on questions whose retrieved context contained the answer: (2*full + partial) / (2*n), 0..1.
# TYPE terlicko_ai_eval_answer_quality gauge
terlicko_ai_eval_answer_quality{model="gpt-x@low"} 0.75
terlicko_ai_eval_answer_quality{model="we\"ird\\model"} NaN
PROM;
        self::assertStringStartsWith($expected . "\n", $text);
        self::assertStringEndsWith("\n", $text);

        self::assertStringContainsString("terlicko_ai_eval_unsupported_answer_ratio{model=\"gpt-x@low\"} 0\n", $text);
        self::assertStringContainsString("terlicko_ai_eval_grounded_ratio{model=\"gpt-x@low\"} 1\n", $text);
        self::assertStringContainsString("terlicko_ai_eval_refusal_when_answerable_ratio{model=\"gpt-x@low\"} 0\n", $text);
        self::assertStringContainsString("terlicko_ai_eval_questions_total{model=\"gpt-x@low\"} 3\n", $text);
        self::assertStringContainsString("terlicko_ai_eval_errors_total{model=\"gpt-x@low\"} 1\n", $text);
        self::assertStringContainsString("terlicko_ai_eval_last_success_timestamp_seconds{model=\"gpt-x@low\"} 1764460800\n", $text);
        self::assertStringContainsString("terlicko_ai_eval_duration_seconds{model=\"gpt-x@low\"} 125.5\n", $text);

        // Every line is a HELP/TYPE comment or `name{model="…"} value`; 8 gauge families x (2 comments + 2 models)
        $lines = array_values(array_filter(explode("\n", $text), static fn (string $l): bool => $l !== ''));
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^(# (HELP|TYPE) terlicko_ai_eval_[a-z_]+ .+|terlicko_ai_eval_[a-z_]+\{model="(?:[^"\\\\]|\\\\.)*"\} (NaN|-?\d+(\.\d+)?))$/', $line);
        }
        self::assertSame(8, substr_count($text, " gauge\n"));
        self::assertCount(32, $lines);
    }

    /**
     * @return array{judge: array<string, mixed>}
     */
    private static function row(bool $answerable, bool $refused, int $grounded, int $correct, bool $clarifying = false): array
    {
        return ['judge' => [
            'answerable_from_context' => $answerable,
            'refused' => $refused,
            'grounded' => $grounded,
            'correct' => $correct,
            'contextual' => 2,
            'language' => 2,
            'clarifying' => $clarifying,
            'errors' => [],
        ]];
    }
}
