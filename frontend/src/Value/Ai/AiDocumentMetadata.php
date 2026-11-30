<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Ai;

use DateTimeImmutable;

/**
 * Metadata stored as JSON in ai_documents.metadata.
 *
 * The JSON shape is a contract read by ContextBuilder - always exactly these keys:
 * type, published_at, valid_until, event_date, url, parent_title.
 */
readonly final class AiDocumentMetadata
{
    public const array TYPES = ['aktualita', 'uredni_deska', 'kalendar_akci', 'sekce', 'stranka', 'faq', 'pdf', 'image'];

    /** Curated answer from Strapi "Terka – otázky a odpovědi" (chat only, not a web page) */
    public const string TYPE_FAQ = 'faq';

    public function __construct(
        public string $type,
        public string $url,
        public null|DateTimeImmutable $publishedAt = null,
        public null|DateTimeImmutable $validUntil = null,
        public null|DateTimeImmutable $eventDate = null,
        public null|string $parentTitle = null,
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown AI document type "%s"', $type));
        }
    }

    /**
     * @return array{type: string, published_at: string|null, valid_until: string|null, event_date: string|null, url: string, parent_title: string|null}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'published_at' => $this->publishedAt?->format('Y-m-d'),
            'valid_until' => $this->validUntil?->format('Y-m-d'),
            'event_date' => $this->eventDate?->format('Y-m-d'),
            'url' => $this->url,
            'parent_title' => $this->parentTitle,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Header prepended to every embedded chunk, so each chunk carries its document context.
     */
    public function chunkHeader(string $title): string
    {
        $lines = ['Dokument: ' . $title];

        if ($this->eventDate !== null) {
            $lines[] = 'Termín: ' . $this->eventDate->format('d.m.Y');
        } elseif ($this->publishedAt !== null) {
            $lines[] = 'Zveřejněno: ' . $this->publishedAt->format('d.m.Y');
        }

        if ($this->validUntil !== null) {
            $lines[] = 'Platnost do: ' . $this->validUntil->format('d.m.Y');
        }

        return implode("\n", $lines);
    }
}
