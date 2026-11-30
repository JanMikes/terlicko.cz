<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

/**
 * One judge verdict for one answer (ai:eval). The judge is an LLM returning JSON, so every
 * field is coerced defensively: a payload missing a required field or with a value out of
 * range is not a verdict at all (fromArray returns null) and the row counts as an error.
 */
readonly final class EvalJudgement
{
    public function __construct(
        public bool $answerableFromContext,
        public bool $refused,
        public int $grounded,
        public int $correct,
        public bool $clarifying = false,
    ) {
    }

    public static function fromArray(mixed $data): ?self
    {
        if (!\is_array($data)) {
            return null;
        }

        $answerable = self::bool($data['answerable_from_context'] ?? null);
        $refused = self::bool($data['refused'] ?? null);
        $grounded = self::score($data['grounded'] ?? null);
        $correct = self::score($data['correct'] ?? null);

        if ($answerable === null || $refused === null || $grounded === null || $correct === null) {
            return null;
        }

        return new self($answerable, $refused, $grounded, $correct, self::bool($data['clarifying'] ?? null) ?? false);
    }

    /**
     * The context did not contain the answer, yet the bot neither refused nor asked a
     * clarifying question and made claims the context does not support (grounded < 2).
     * A grounded==2 non-refusal is fine: it only said what the context does say, or used
     * the allowed general referral (office phone).
     */
    public function isUnsupportedAnswer(): bool
    {
        return !$this->answerableFromContext
            && !$this->refused
            && !$this->clarifying
            && $this->grounded < 2;
    }

    private static function bool(mixed $value): ?bool
    {
        return match (true) {
            \is_bool($value) => $value,
            $value === 1, $value === '1', $value === 'true' => true,
            $value === 0, $value === '0', $value === 'false' => false,
            default => null,
        };
    }

    private static function score(mixed $value): ?int
    {
        if (\is_int($value)) {
            $score = $value;
        } elseif (\is_string($value) && ctype_digit($value)) {
            $score = (int) $value;
        } elseif (\is_float($value) && floor($value) === $value) {
            $score = (int) $value;
        } else {
            return null;
        }

        return $score >= 0 && $score <= 2 ? $score : null;
    }
}
