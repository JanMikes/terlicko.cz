<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

use DateTimeImmutable;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Terlicko\Web\Exceptions\AiSourceUnavailable;
use Terlicko\Web\Services\Strapi\StrapiContent;
use Terlicko\Web\Services\Strapi\StrapiLinkHelper;
use Terlicko\Web\Value\Ai\AiAttachment;
use Terlicko\Web\Value\Ai\AiContentItem;
use Terlicko\Web\Value\Ai\AiDocumentMetadata;
use Terlicko\Web\Value\Content\Data\FileData;
use Terlicko\Web\Value\Content\Data\ImageData;
use Terlicko\Web\Value\Content\Data\KalendarAkciData;
use Terlicko\Web\Value\Content\Data\SekceData;
use Terlicko\Web\Value\Content\Data\SouboryKeStazeniComponentData;
use Terlicko\Web\Value\Content\Data\TerkaFaqData;
use Terlicko\Web\Value\Content\Data\UredniDeskaData;

/**
 * Extracts and normalizes content from Strapi for AI RAG ingestion.
 * Only publicly visible, non-expired content is extracted.
 */
readonly final class AiContentExtractor
{
    public const string PUBLIC_BASE_URL = 'https://terlicko.cz';

    // Strapi maxLimit (strapi/config/api.js) - fetch everything, not just the default 100/500
    private const int FETCH_LIMIT = 1000;

    /**
     * Fragment that makes a FAQ answer's source URL unique. FAQ entries are not web pages:
     * the URL points to the page the editor set as the source (or the homepage), and the
     * fragment keeps the document apart from that page's own document. Browsers ignore
     * an unknown fragment, so the citation in the chat never 404s.
     */
    public const string FAQ_FRAGMENT_PREFIX = 'terka-faq-';

    /**
     * Content types (AiDocumentMetadata type) that come from Strapi entries, in the order
     * extractAll() yields them. FAQ is separate: it is optional (see extractTerkaFaq()).
     */
    public const array ENTRY_TYPES = ['uredni_deska', 'aktualita', 'kalendar_akci', 'sekce'];

    public function __construct(
        private StrapiContent $strapiContent,
        private StrapiLinkHelper $strapiLinkHelper,
        private ContentNormalizer $contentNormalizer,
    ) {}

    /**
     * Extract all content types. The order matters: when a file is attached to several
     * items, the first item wins as its parent (see buildFileParents()).
     *
     * @return iterable<AiContentItem>
     */
    public function extractAll(): iterable
    {
        yield from $this->extractUredniDeska();
        yield from $this->extractAktuality();
        yield from $this->extractKalendarAkci();
        yield from $this->extractSekce();
    }

    /**
     * Items of one content type (AiDocumentMetadata type), for a targeted re-ingest.
     *
     * @return iterable<AiContentItem>
     * @throws AiSourceUnavailable for the FAQ when Strapi does not serve it (yet)
     */
    public function extractType(string $type): iterable
    {
        return match ($type) {
            'uredni_deska' => $this->extractUredniDeska(),
            'aktualita' => $this->extractAktuality(),
            'kalendar_akci' => $this->extractKalendarAkci(),
            'sekce' => $this->extractSekce(),
            AiDocumentMetadata::TYPE_FAQ => $this->extractTerkaFaq(),
            default => throw new \InvalidArgumentException(sprintf('Unknown AI content type "%s"', $type)),
        };
    }

    /**
     * Published, non-expired curated answers (Strapi "Terka – otázky a odpovědi").
     * Eager (not a generator), so a missing permission surfaces here, before any ingesting.
     *
     * @return list<AiContentItem>
     * @throws AiSourceUnavailable when Strapi answers 403/404 (type not deployed or token without permission)
     */
    public function extractTerkaFaq(): array
    {
        try {
            $entries = $this->strapiContent->getTerkaFaqData();
        } catch (ClientException $exception) {
            $status = $exception->getResponse()->getStatusCode();
            if ($status === 403 || $status === 404) {
                throw new AiSourceUnavailable(sprintf('Strapi terka-faqs answered %d (check the API token permission find/findOne for "Terka – otázky a odpovědi")', $status), previous: $exception);
            }

            throw $exception;
        }

        $items = [];
        foreach ($entries as $entry) {
            if ($entry->Otazka === '' || $entry->Odpoved === '') {
                continue;
            }

            $items[] = new AiContentItem(
                title: $entry->Otazka,
                normalizedText: self::faqText($entry),
                metadata: new AiDocumentMetadata(
                    type: AiDocumentMetadata::TYPE_FAQ,
                    url: self::faqUrl($entry),
                    publishedAt: $entry->publishedAt,
                    validUntil: $entry->PlatnostDo,
                ),
            );
        }

        return $items;
    }

    private static function faqText(TerkaFaqData $entry): string
    {
        $parts = [
            'Otázka: ' . $entry->Otazka,
            "Odpověď:\n" . $entry->Odpoved,
        ];

        if ($entry->KlicovaSlova !== null) {
            $parts[] = 'Klíčová slova: ' . $entry->KlicovaSlova;
        }

        return implode("\n\n", $parts);
    }

    /**
     * Citable URL: the editor's source link (absolute, or a path on terlicko.cz), else the
     * homepage - never a guessed page. Plus a per-entry fragment (see FAQ_FRAGMENT_PREFIX).
     */
    public static function faqUrl(TerkaFaqData $entry): string
    {
        $url = self::PUBLIC_BASE_URL . '/';
        $source = $entry->ZdrojUrl;

        if ($source !== null && preg_match('/\s/', $source) !== 1) {
            if (preg_match('~^(www\.)?terlicko\.cz(/|$)~i', $source) === 1) {
                $source = 'https://' . $source;
            }

            if (preg_match('~^https?://[^/]+~i', $source) === 1 || str_starts_with($source, '/')) {
                $url = self::publicUrl($source);
            }
        }

        // One fragment only: an anchor of the source page is replaced by ours
        $url = explode('#', $url, 2)[0];

        return $url . '#' . self::FAQ_FRAGMENT_PREFIX . $entry->documentId;
    }

    /**
     * Map of public file URL => the content item it is attached to (first item wins) and the file's label there.
     *
     * @param iterable<AiContentItem> $items
     * @return array<string, array{item: AiContentItem, name: string}>
     */
    public function buildFileParents(iterable $items): array
    {
        $parents = [];

        foreach ($items as $item) {
            foreach ($item->attachments as $attachment) {
                $parents[$attachment->url] ??= ['item' => $item, 'name' => $attachment->name];
            }
        }

        return $parents;
    }

    /**
     * Title and metadata for an uploaded file (PDF/image). Files attached to a content item
     * are titled "<parent title> – <file label>" and inherit the parent's dates.
     *
     * @param 'pdf'|'image' $type
     * @param array<string, array{item: AiContentItem, name: string}> $fileParents
     * @return array{title: string, metadata: AiDocumentMetadata}
     */
    public function describeFile(
        string $type,
        string $publicUrl,
        string $fileName,
        null|string $caption,
        DateTimeImmutable $uploadedAt,
        array $fileParents,
    ): array {
        $parent = $fileParents[$publicUrl] ?? null;

        if ($parent === null) {
            return [
                'title' => self::withoutExtension($caption ?: $fileName),
                'metadata' => new AiDocumentMetadata(type: $type, url: $publicUrl, publishedAt: $uploadedAt),
            ];
        }

        $parentItem = $parent['item'];

        return [
            'title' => $parentItem->title . ' – ' . self::withoutExtension($parent['name']),
            'metadata' => new AiDocumentMetadata(
                type: $type,
                url: $publicUrl,
                publishedAt: $parentItem->metadata->publishedAt ?? $uploadedAt,
                validUntil: $parentItem->metadata->validUntil,
                eventDate: $parentItem->metadata->eventDate,
                parentTitle: $parentItem->title,
            ),
        ];
    }

    private static function withoutExtension(string $name): string
    {
        return preg_replace('/\.(pdf|jpe?g|png|gif|webp|docx?|xlsx?)$/i', '', trim($name)) ?? $name;
    }

    /**
     * Public URLs of files attached to úřední deska items that are hidden or expired.
     * Such files must not be indexed (unless also attached to some visible item).
     *
     * @return array<string, true>
     */
    public function extractHiddenAttachmentUrls(): array
    {
        $visibleSlugs = [];
        foreach ($this->strapiContent->getUredniDeskyData(limit: self::FETCH_LIMIT, shouldHideIfExpired: true) as $item) {
            $visibleSlugs[(string) $item->slug] = true;
        }

        $hidden = [];
        foreach ($this->strapiContent->getUredniDeskyData(limit: self::FETCH_LIMIT) as $item) {
            if (isset($visibleSlugs[(string) $item->slug])) {
                continue;
            }

            foreach ($item->Soubory as $file) {
                $hidden[self::publicUrl($file->url)] = true;
            }
        }

        return $hidden;
    }

    /**
     * @return iterable<AiContentItem>
     */
    public function extractAktuality(): iterable
    {
        // getAktualityData() only returns items with Zobrazovat = true
        foreach ($this->strapiContent->getAktualityData(limit: self::FETCH_LIMIT) as $item) {
            $attachments = $this->fileAttachments($item->Soubory);
            $text = $item->Popis . $this->attachmentsText($attachments);

            if ($item->Obrazek !== null) {
                $attachments[] = $this->imageAttachment($item->Obrazek);
            }

            yield new AiContentItem(
                title: $item->Nadpis,
                normalizedText: $text,
                metadata: new AiDocumentMetadata(
                    type: 'aktualita',
                    url: self::PUBLIC_BASE_URL . '/aktualita/' . $item->slug,
                    publishedAt: $item->DatumZverejneni,
                ),
                attachments: $attachments,
            );
        }
    }

    /**
     * @return iterable<AiContentItem>
     */
    public function extractSekce(): iterable
    {
        foreach ($this->strapiContent->getSectionSlugs() as $slug => $sectionBasic) {
            $section = $this->strapiContent->getSekceData($slug);
            $relativeUrl = $this->strapiLinkHelper->getLinkForSlug($slug);

            // Skip sections with invalid URLs
            if ($relativeUrl === '#') {
                continue;
            }

            $normalizedText = $this->normalizeSekceContent($section);

            // Skip sections with no meaningful content
            if (trim($normalizedText) === '') {
                continue;
            }

            $attachments = [];
            foreach ($section->Komponenty as $component) {
                if ($component->data instanceof SouboryKeStazeniComponentData) {
                    foreach ($component->data->Soubor as $soubor) {
                        if ($soubor->Soubor !== null) {
                            $attachments[] = new AiAttachment(self::publicUrl($soubor->Soubor->url), $soubor->Nadpis);
                        }
                    }
                }
            }

            yield new AiContentItem(
                title: $section->Nazev,
                normalizedText: $normalizedText,
                metadata: new AiDocumentMetadata(
                    type: 'sekce',
                    url: self::PUBLIC_BASE_URL . $relativeUrl,
                ),
                attachments: $attachments,
            );
        }
    }

    /**
     * Only visible (Zobrazovat) and non-expired notices.
     *
     * @return iterable<AiContentItem>
     */
    public function extractUredniDeska(): iterable
    {
        $items = $this->strapiContent->getUredniDeskyData(limit: self::FETCH_LIMIT, shouldHideIfExpired: true);

        foreach ($items as $item) {
            $attachments = $this->fileAttachments($item->Soubory);

            yield new AiContentItem(
                title: $item->Nadpis,
                normalizedText: $this->normalizeUredniDeskaContent($item, $attachments),
                metadata: new AiDocumentMetadata(
                    type: 'uredni_deska',
                    url: self::PUBLIC_BASE_URL . '/uredni-deska/dokument/' . $item->slug,
                    publishedAt: $item->Datum_zverejneni,
                    validUntil: $item->Datum_stazeni,
                ),
                attachments: $attachments,
            );
        }
    }

    /**
     * Upcoming calendar events. Every event gets its own URL (detail page if it has a slug).
     *
     * @return iterable<AiContentItem>
     */
    public function extractKalendarAkci(): iterable
    {
        $usedUrls = [];

        foreach ($this->strapiContent->getKalendarAkciData() as $item) {
            $attachments = $item->Dokumenty !== null ? $this->souboryAttachments($item->Dokumenty) : [];
            $normalizedText = $this->normalizeKalendarAkciContent($item, $attachments);

            // Skip events without meaningful content
            if (trim($normalizedText) === '') {
                continue;
            }

            if ($item->FotkaDetail !== null) {
                $attachments[] = $this->imageAttachment($item->FotkaDetail);
            }

            $url = self::uniqueUrl($this->eventUrl($item), $usedUrls);
            $usedUrls[$url] = true;

            yield new AiContentItem(
                title: $item->Nazev ?? 'Událost',
                normalizedText: $normalizedText,
                metadata: new AiDocumentMetadata(
                    type: 'kalendar_akci',
                    url: $url,
                    publishedAt: null,
                    validUntil: $item->DatumDo,
                    eventDate: $item->Datum,
                ),
                attachments: $attachments,
            );
        }
    }

    public static function publicUrl(string $url): string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return self::PUBLIC_BASE_URL . '/' . ltrim($url, '/');
    }

    private function eventUrl(KalendarAkciData $item): string
    {
        if ($item->slug !== null && $item->slug !== '') {
            return self::PUBLIC_BASE_URL . '/kalendar-akci/' . rawurlencode($item->slug);
        }

        // No detail page - anchor on the calendar listing, stable across runs
        $fragment = (new AsciiSlugger('cs'))->slug($item->Nazev ?? 'udalost')->lower()->toString();
        if ($item->Datum !== null) {
            $fragment .= '-' . $item->Datum->format('Y-m-d');
        }

        return self::PUBLIC_BASE_URL . '/kalendar-akci#' . $fragment;
    }

    /**
     * @param array<string, true> $usedUrls
     */
    private static function uniqueUrl(string $url, array $usedUrls): string
    {
        $candidate = $url;
        $separator = str_contains($url, '#') ? '-' : '#';

        for ($i = 2; isset($usedUrls[$candidate]); $i++) {
            $candidate = $url . $separator . $i;
        }

        return $candidate;
    }

    /**
     * @param array<FileData> $files
     * @return list<AiAttachment>
     */
    private function fileAttachments(array $files): array
    {
        return array_values(array_map(
            fn (FileData $file): AiAttachment => new AiAttachment(self::publicUrl($file->url), $file->caption ?: $file->name),
            $files,
        ));
    }

    /**
     * @return list<AiAttachment>
     */
    private function souboryAttachments(SouboryKeStazeniComponentData $soubory): array
    {
        $attachments = [];
        foreach ($soubory->Soubor as $soubor) {
            if ($soubor->Soubor !== null) {
                $attachments[] = new AiAttachment(self::publicUrl($soubor->Soubor->url), $soubor->Nadpis);
            }
        }

        return $attachments;
    }

    private function imageAttachment(ImageData $image): AiAttachment
    {
        return new AiAttachment(self::publicUrl($image->url), $image->caption ?: $image->name);
    }

    /**
     * @param list<AiAttachment> $attachments
     */
    private function attachmentsText(array $attachments): string
    {
        if ($attachments === []) {
            return '';
        }

        $text = "\n\n**Přílohy:**\n";
        foreach ($attachments as $attachment) {
            $text .= sprintf("- [%s](%s)\n", $attachment->name, $attachment->url);
        }

        return $text;
    }

    private function normalizeSekceContent(SekceData $section): string
    {
        $parts = [];

        if ($section->Meta_description !== null && $section->Meta_description !== '') {
            $parts[] = $section->Meta_description;
        }

        foreach ($section->Komponenty as $component) {
            $normalized = $this->contentNormalizer->normalizeComponent($component);
            if ($normalized !== '') {
                $parts[] = $normalized;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param list<AiAttachment> $attachments
     */
    private function normalizeUredniDeskaContent(UredniDeskaData $item, array $attachments): string
    {
        $parts = [];

        if ($item->Popis !== null && $item->Popis !== '') {
            $parts[] = $item->Popis;
        }

        $parts[] = '**Datum zveřejnění:** ' . $item->Datum_zverejneni->format('d.m.Y');

        if ($item->Datum_stazeni !== null) {
            $parts[] = '**Platnost do:** ' . $item->Datum_stazeni->format('d.m.Y');
        }

        if (count($item->Kategorie) > 0) {
            $categories = array_map(fn($k) => $k->Nazev, $item->Kategorie);
            $parts[] = '**Kategorie:** ' . implode(', ', $categories);
        }

        if ($item->Zodpovedna_osoba !== null) {
            $person = $item->Zodpovedna_osoba;
            $personInfo = $person->Jmeno;
            if ($person->Email !== null) {
                $personInfo .= ', ' . $person->Email;
            }
            if ($person->Telefon !== null) {
                $personInfo .= ', ' . $person->Telefon;
            }
            $parts[] = '**Zodpovědná osoba:** ' . $personInfo;
        }

        return implode("\n\n", $parts) . $this->attachmentsText($attachments);
    }

    /**
     * @param list<AiAttachment> $attachments
     */
    private function normalizeKalendarAkciContent(KalendarAkciData $item, array $attachments): string
    {
        $parts = [];

        if ($item->Popis !== null && $item->Popis !== '') {
            $parts[] = $item->Popis;
        }

        if ($item->Datum !== null) {
            $dateStr = $item->Datum->format('d.m.Y H:i');
            if ($item->DatumDo !== null) {
                $dateStr .= ' - ' . $item->DatumDo->format('d.m.Y H:i');
            }
            $parts[] = '**Termín:** ' . $dateStr;
        }

        if ($item->MistoKonani !== null && $item->MistoKonani !== '') {
            $parts[] = '**Místo konání:** ' . $item->MistoKonani;
        }

        if ($item->Poradatel !== null && $item->Poradatel !== '') {
            $parts[] = '**Pořadatel:** ' . $item->Poradatel;
        }

        return implode("\n\n", $parts) . $this->attachmentsText($attachments);
    }
}
