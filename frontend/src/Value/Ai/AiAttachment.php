<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

/**
 * A file attached to a Strapi content item
 */
readonly final class AiAttachment
{
    public function __construct(
        public string $url, // public absolute URL
        public string $name,
    ) {}
}
