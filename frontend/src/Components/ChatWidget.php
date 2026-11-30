<?php

declare(strict_types=1);

namespace Terlicko\Web\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Terlicko\Web\Services\Ai\Handoff\HandoffConfig;

#[AsTwigComponent]
readonly final class ChatWidget
{
    // Chat logic is handled in the Stimulus controller; this only passes config flags to it

    public function __construct(
        private HandoffConfig $handoffConfig,
    ) {
    }

    public function isHandoffEnabled(): bool
    {
        return $this->handoffConfig->isEnabled();
    }
}
