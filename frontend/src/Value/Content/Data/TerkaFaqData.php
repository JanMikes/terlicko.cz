<?php

declare(strict_types=1);

namespace Terlicko\Web\Value\Content\Data;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Curated question/answer for the AI assistant Terka (Strapi "Terka – otázky a odpovědi").
 * Used only by the chat, never rendered on the website.
 *
 * @phpstan-type TerkaFaqDataArray array{
 *     documentId: string,
 *     Otazka: string,
 *     Odpoved: string,
 *     Klicova_slova: null|string,
 *     Kategorie: null|string,
 *     Platnost_do: null|string,
 *     Zdroj_url: null|string,
 *     publishedAt: null|string,
 * }
 */
readonly final class TerkaFaqData
{
    /** @use CanCreateManyFromStrapiResponse<TerkaFaqDataArray> */
    use CanCreateManyFromStrapiResponse;

    public function __construct(
        public string $documentId,
        public string $Otazka,
        public string $Odpoved,
        public null|string $KlicovaSlova,
        public null|string $Kategorie,
        public null|DateTimeImmutable $PlatnostDo,
        public null|string $ZdrojUrl,
        public null|DateTimeImmutable $publishedAt,
    ) {
    }

    /**
     * @param TerkaFaqDataArray $data
     */
    public static function createFromStrapiResponse(array $data): self
    {
        $publishedAt = null;
        if ($data['publishedAt'] !== null) {
            $publishedAt = (new DateTimeImmutable($data['publishedAt'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Europe/Prague'));
        }

        return new self(
            documentId: $data['documentId'],
            Otazka: trim($data['Otazka']),
            Odpoved: trim($data['Odpoved']),
            KlicovaSlova: self::nonEmpty($data['Klicova_slova']),
            Kategorie: self::nonEmpty($data['Kategorie']),
            PlatnostDo: $data['Platnost_do'] !== null ? new DateTimeImmutable($data['Platnost_do']) : null,
            ZdrojUrl: self::nonEmpty($data['Zdroj_url']),
            publishedAt: $publishedAt,
        );
    }

    private static function nonEmpty(null|string $value): null|string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
