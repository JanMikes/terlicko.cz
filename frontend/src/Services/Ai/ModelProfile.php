<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

/**
 * Which OpenAI model to call and how to parametrise the request.
 *
 * Classic models (gpt-4o family) take `temperature`; reasoning models (gpt-5+/gpt-6
 * family) reject it and take `reasoning_effort` instead. The profile is a reasoning
 * profile exactly when a reasoning effort is configured, so switching models is an
 * env change (AI_*_MODEL + AI_*_REASONING_EFFORT) and never a code change.
 */
readonly final class ModelProfile
{
    /**
     * Extra output budget for hidden reasoning tokens: `max_completion_tokens` counts them,
     * and a too-small cap returns an EMPTY answer with finish_reason=length.
     */
    private const int REASONING_HEADROOM = 2000;

    public function __construct(
        public string $model,
        public ?string $reasoningEffort = null,
    ) {
    }

    public static function fromEnv(string $model, string $reasoningEffort): self
    {
        $reasoningEffort = trim($reasoningEffort);

        return new self(trim($model), $reasoningEffort === '' ? null : $reasoningEffort);
    }

    public function isReasoning(): bool
    {
        return $this->reasoningEffort !== null;
    }

    /**
     * @return array{model: string, max_completion_tokens: int, temperature?: float, reasoning_effort?: string}
     */
    public function requestParams(int $maxOutputTokens, float $temperature): array
    {
        if ($this->reasoningEffort === null) {
            return [
                'model' => $this->model,
                'max_completion_tokens' => $maxOutputTokens,
                'temperature' => $temperature,
            ];
        }

        return [
            'model' => $this->model,
            'max_completion_tokens' => $maxOutputTokens + ($this->reasoningEffort === 'none' ? 0 : self::REASONING_HEADROOM),
            'reasoning_effort' => $this->reasoningEffort,
        ];
    }

    public function label(): string
    {
        return $this->reasoningEffort === null ? $this->model : "{$this->model}@{$this->reasoningEffort}";
    }
}
