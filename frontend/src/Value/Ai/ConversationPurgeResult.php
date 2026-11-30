<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

readonly final class ConversationPurgeResult
{
    public function __construct(
        public int $conversations,
        public int $messages,
        public int $feedback,
        public int $offtopicViolations,
    ) {
    }

    public function add(self $other): self
    {
        return new self(
            $this->conversations + $other->conversations,
            $this->messages + $other->messages,
            $this->feedback + $other->feedback,
            $this->offtopicViolations + $other->offtopicViolations,
        );
    }
}
