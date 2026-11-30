<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

/**
 * Normalized content item for AI RAG ingestion
 */
readonly final class AiContentItem
{
    /**
     * @param list<AiAttachment> $attachments Files (PDFs, images) attached to this item
     */
    public function __construct(
        public string $title,
        public string $normalizedText,
        public AiDocumentMetadata $metadata,
        public array $attachments = [],
    ) {}

    public function url(): string
    {
        return $this->metadata->url;
    }
}
