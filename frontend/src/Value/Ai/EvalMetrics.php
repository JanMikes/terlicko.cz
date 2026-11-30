<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

/**
 * Aggregated quality of one model over one ai:eval run, and its Prometheus textfile form.
 *
 * Definitions (n_* = rows the judge graded; a row with an API error or an unusable judge
 * payload is an ERROR and is excluded from every ratio):
 *
 *  - answer_quality             over rows where answerable_from_context = true:
 *                               sum(correct) / (2 * n_answerable) = (2*full + partial) / (2*n)
 *  - unsupported_answer_ratio   over ALL graded rows: share where the context did NOT contain
 *                               the answer, the bot did not refuse, did not ask a clarifying
 *                               question, and grounded < 2 (see EvalJudgement::isUnsupportedAnswer)
 *  - grounded_ratio             over ALL graded rows: share with grounded = 2
 *  - refusal_when_answerable_ratio
 *                               over rows where answerable_from_context = true: share refused with correct = 0
 *
 * A ratio with an empty denominator is NaN (never 0 or 1: it would fake a good or bad score).
 */
readonly final class EvalMetrics
{
    public function __construct(
        public string $model,
        public int $questions,
        public int $errors,
        public int $judged,
        public int $answerable,
        public float $answerQuality,
        public float $unsupportedAnswerRatio,
        public float $groundedRatio,
        public float $refusalWhenAnswerableRatio,
    ) {
    }

    /**
     * @param list<array<mixed>> $rows ai:eval output rows of ONE model ('error' and/or 'judge' keys)
     */
    public static function fromRows(string $model, array $rows): self
    {
        $errors = 0;
        $judged = 0;
        $answerable = 0;
        $correctPoints = 0;
        $refusedWhenAnswerable = 0;
        $unsupported = 0;
        $grounded = 0;

        foreach ($rows as $row) {
            $judgement = isset($row['error']) ? null : EvalJudgement::fromArray($row['judge'] ?? null);
            if ($judgement === null) {
                $errors++;

                continue;
            }

            $judged++;
            if ($judgement->grounded === 2) {
                $grounded++;
            }
            if ($judgement->isUnsupportedAnswer()) {
                $unsupported++;
            }
            if ($judgement->answerableFromContext) {
                $answerable++;
                $correctPoints += $judgement->correct;
                // A full answer that also says one detail is missing is flagged "refused" by the
                // judge; only a refusal that delivered nothing (correct 0) is a real miss.
                if ($judgement->refused && $judgement->correct === 0) {
                    $refusedWhenAnswerable++;
                }
            }
        }

        return new self(
            model: $model,
            questions: \count($rows),
            errors: $errors,
            judged: $judged,
            answerable: $answerable,
            answerQuality: self::ratio($correctPoints, 2 * $answerable),
            unsupportedAnswerRatio: self::ratio($unsupported, $judged),
            groundedRatio: self::ratio($grounded, $judged),
            refusalWhenAnswerableRatio: self::ratio($refusedWhenAnswerable, $answerable),
        );
    }

    public function errorRatio(): float
    {
        return $this->questions === 0 ? 1.0 : $this->errors / $this->questions;
    }

    /**
     * node_exporter textfile-collector format: one HELP/TYPE per family, one sample per model.
     *
     * @param list<self> $metrics
     */
    public static function renderPrometheus(array $metrics, int $finishedAt, float $durationSeconds): string
    {
        $families = [
            'answer_quality' => ['Answer quality on questions whose retrieved context contained the answer: (2*full + partial) / (2*n), 0..1.', static fn (self $m): float => $m->answerQuality],
            'unsupported_answer_ratio' => ['Share of graded questions answered although the context did not contain the answer (not refused, not a clarifying question, grounded < 2).', static fn (self $m): float => $m->unsupportedAnswerRatio],
            'grounded_ratio' => ['Share of graded answers whose every factual claim is supported by the context (grounded = 2).', static fn (self $m): float => $m->groundedRatio],
            'refusal_when_answerable_ratio' => ['Share of questions with the answer in the context that the bot refused without answering (correct 0).', static fn (self $m): float => $m->refusalWhenAnswerableRatio],
            'questions_total' => ['Questions evaluated in the last completed run.', static fn (self $m): float => $m->questions],
            'errors_total' => ['Questions of the last completed run that failed (API error or unusable judge verdict).', static fn (self $m): float => $m->errors],
            'last_success_timestamp_seconds' => ['Unix time the last eval run completed and wrote this file.', static fn (self $m): float => $finishedAt],
            'duration_seconds' => ['Wall-clock duration of the last completed eval run.', static fn (self $m): float => $durationSeconds],
        ];

        $out = '';
        foreach ($families as $suffix => [$help, $value]) {
            $name = 'terlicko_ai_eval_' . $suffix;
            $out .= "# HELP $name $help\n# TYPE $name gauge\n";
            foreach ($metrics as $m) {
                $out .= \sprintf("%s{model=\"%s\"} %s\n", $name, self::escapeLabel($m->model), self::formatValue($value($m)));
            }
        }

        return $out;
    }

    private static function ratio(int $numerator, int $denominator): float
    {
        return $denominator === 0 ? NAN : $numerator / $denominator;
    }

    private static function escapeLabel(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }

    private static function formatValue(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(\sprintf('%.6F', $value), '0'), '.');
    }
}
