<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai\Handoff;

/**
 * Where unanswered chat questions are e-mailed to. The feature is off (offer hidden,
 * endpoint 404) until AI_HANDOFF_EMAIL_TO and AI_HANDOFF_EMAIL_FROM are both set.
 */
readonly final class HandoffConfig
{
    public function __construct(
        private string $recipient,
        private string $sender,
    ) {
    }

    public function isEnabled(): bool
    {
        return trim($this->recipient) !== '' && trim($this->sender) !== '';
    }

    public function getRecipient(): string
    {
        return trim($this->recipient);
    }

    public function getSender(): string
    {
        return trim($this->sender);
    }
}
