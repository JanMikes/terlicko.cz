<?php

declare(strict_types=1);

namespace Terlicko\Web\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * "Dirty" marker written by the Strapi webhook: content of this type (or this media file)
 * changed and must be re-indexed. Processed by ai:ingest-pending (cron, every few minutes),
 * never inside the web request. Accessed through AiReindexQueue (plain DBAL).
 */
#[ORM\Entity]
#[ORM\Table(name: 'ai_reindex_requests')]
class AiReindexRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;

    public function __construct(
        /** AiDocumentMetadata content type (aktualita, uredni_deska, kalendar_akci, sekce, faq) or "media" */
        #[ORM\Column(type: Types::STRING, length: 30)]
        private string $source,
        /** Strapi documentId of the entry, or the file URL for media */
        #[ORM\Column(type: Types::STRING, length: 1000, nullable: true)]
        private null|string $reference,
        /** Strapi webhook event, e.g. entry.publish, media.delete */
        #[ORM\Column(type: Types::STRING, length: 40)]
        private string $event,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $requestedAt,
        #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
        private int $attempts = 0,
    ) {}

    public function getId(): int
    {
        return $this->id;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getReference(): null|string
    {
        return $this->reference;
    }

    public function getEvent(): string
    {
        return $this->event;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }
}
