<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services\Ai;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Exceptions\AiSourceUnavailable;
use Terlicko\Web\Services\Ai\AiContentExtractor;
use Terlicko\Web\Services\Ai\ContentNormalizer;
use Terlicko\Web\Services\Strapi\StrapiApiClient;
use Terlicko\Web\Services\Strapi\StrapiContent;
use Terlicko\Web\Services\Strapi\StrapiLinkHelper;
use Terlicko\Web\Value\Ai\AiContentItem;
use Terlicko\Web\Value\Content\Data\TerkaFaqData;

final class AiContentExtractorTest extends TestCase
{
    /** @var list<array<string, mixed>> filters of every úřední deska request */
    private array $uredniDeskaFilters = [];

    /** @var list<array<string, mixed>> filters of every FAQ request */
    private array $faqFilters = [];

    public function testFaqEntryBecomesQuestionAnswerDocumentWithCitableUrl(): void
    {
        $extractor = $this->extractor(faq: [
            $this->faq('doc1', 'Kolik stojí poplatek za psa?', "Za prvního psa **300 Kč** ročně.", 'pes, psí známka', '2027-03-31', '/obecni-urad/poplatky'),
            $this->faq('doc2', 'Kde je sběrný dvůr?', 'Na ulici Lidická.', null, null, null),
        ]);

        $items = $extractor->extractTerkaFaq();

        self::assertCount(2, $items);
        self::assertSame('Kolik stojí poplatek za psa?', $items[0]->title);
        self::assertSame("Otázka: Kolik stojí poplatek za psa?\n\nOdpověď:\nZa prvního psa **300 Kč** ročně.\n\nKlíčová slova: pes, psí známka", $items[0]->normalizedText);
        self::assertSame([
            'type' => 'faq',
            'published_at' => '2026-11-20',
            'valid_until' => '2027-03-31',
            'event_date' => null,
            'url' => 'https://terlicko.cz/obecni-urad/poplatky#terka-faq-doc1',
            'parent_title' => null,
        ], $items[0]->metadata->toArray());

        // No source link: the homepage (exists for sure), still unique per entry
        self::assertSame('https://terlicko.cz/#terka-faq-doc2', $items[1]->url());
        self::assertStringNotContainsString('Klíčová slova', $items[1]->normalizedText);

        // Only non-expired entries are requested
        self::assertSame(
            [['Platnost_do' => ['$null' => '1']], ['Platnost_do' => ['$gte' => '2026-11-30']]],
            $this->faqFilters[0]['$or'],
        );
    }

    /**
     * @return iterable<string, array{null|string, string}>
     */
    public static function faqSourceUrls(): iterable
    {
        yield 'path on the website' => ['/kontakty', 'https://terlicko.cz/kontakty#terka-faq-x'];
        yield 'absolute external' => ['https://www.mvcr.cz/obcanske-prukazy', 'https://www.mvcr.cz/obcanske-prukazy#terka-faq-x'];
        yield 'own domain without scheme' => ['terlicko.cz/odpady', 'https://terlicko.cz/odpady#terka-faq-x'];
        yield 'anchor replaced by ours' => ['/odpady#svoz', 'https://terlicko.cz/odpady#terka-faq-x'];
        yield 'not a link -> homepage' => ['viz úřední deska', 'https://terlicko.cz/#terka-faq-x'];
        yield 'relative without slash -> homepage' => ['odpady', 'https://terlicko.cz/#terka-faq-x'];
        yield 'empty -> homepage' => [null, 'https://terlicko.cz/#terka-faq-x'];
    }

    #[DataProvider('faqSourceUrls')]
    public function testFaqCitationUrl(null|string $source, string $expected): void
    {
        $entry = TerkaFaqData::createFromStrapiResponse($this->faq('x', 'Otázka?', 'Odpověď.', null, null, $source));

        self::assertSame($expected, AiContentExtractor::faqUrl($entry));
    }

    public function testFaqWithoutApiPermissionIsReportedAsUnavailable(): void
    {
        $extractor = $this->extractor(faqStatus: 403);

        $this->expectException(AiSourceUnavailable::class);
        $extractor->extractTerkaFaq();
    }

    public function testEveryCalendarEventGetsItsOwnUrl(): void
    {
        $extractor = $this->extractor(events: [
            $this->event('Ples', 'ples-2026', '2026-12-05T18:00:00.000Z'),
            $this->event('Rozsvícení stromu', null, '2026-12-01T16:00:00.000Z'),
            $this->event('Rozsvícení stromu', null, '2026-12-01T16:00:00.000Z'),
            $this->event('Tvoření', null, '2026-12-10T16:00:00.000Z'),
        ]);

        $items = iterator_to_array($extractor->extractKalendarAkci(), false);
        $urls = array_map(static fn (AiContentItem $item): string => $item->url(), $items);

        self::assertSame([
            'https://terlicko.cz/kalendar-akci/ples-2026',
            'https://terlicko.cz/kalendar-akci#rozsviceni-stromu-2026-12-01',
            'https://terlicko.cz/kalendar-akci#rozsviceni-stromu-2026-12-01-2',
            'https://terlicko.cz/kalendar-akci#tvoreni-2026-12-10',
        ], $urls);
    }

    public function testCalendarEventMetadataAndTextWithoutDuplicatedDescription(): void
    {
        $extractor = $this->extractor(events: [
            $this->event('Ples', 'ples', '2026-12-05T18:00:00.000Z', '2026-12-06T02:00:00.000Z', 'Tradiční obecní ples.'),
        ]);

        $item = iterator_to_array($extractor->extractKalendarAkci(), false)[0];

        self::assertSame(1, substr_count($item->normalizedText, 'Tradiční obecní ples.'));
        self::assertSame([
            'type' => 'kalendar_akci',
            'published_at' => null,
            'valid_until' => '2026-12-06',
            'event_date' => '2026-12-05',
            'url' => 'https://terlicko.cz/kalendar-akci/ples',
            'parent_title' => null,
        ], $item->metadata->toArray());
    }

    public function testUredniDeskaRequestsOnlyVisibleNonExpiredItems(): void
    {
        $extractor = $this->extractor(uredniDeskaVisible: [$this->notice('Rozpočet 2027', 'rozpocet', '/uploads/rozpocet_2027.pdf')]);

        $items = iterator_to_array($extractor->extractUredniDeska(), false);

        self::assertCount(1, $items);
        self::assertSame('Zobrazovat', array_key_first($this->uredniDeskaFilters[0]));
        self::assertSame(['$eq' => '1'], $this->uredniDeskaFilters[0]['Zobrazovat']);
        self::assertSame(
            [['Datum_stazeni' => ['$null' => '1']], ['Datum_stazeni' => ['$gte' => '2026-11-30']]],
            $this->uredniDeskaFilters[0]['$or'],
        );

        $item = $items[0];
        self::assertStringContainsString('[Rozpočet 2027 příloha](https://terlicko.cz/uploads/rozpocet_2027.pdf)', $item->normalizedText);
        self::assertSame('2026-12-31', $item->metadata->toArray()['valid_until']);
    }

    public function testFilesOfHiddenOrExpiredNoticesAreExcluded(): void
    {
        $visible = $this->notice('Rozpočet 2027', 'rozpocet', '/uploads/rozpocet_2027.pdf');
        $expired = $this->notice('Stará vyhláška', 'stara', '/uploads/stara.pdf');

        $hidden = $this->extractor(uredniDeskaVisible: [$visible], uredniDeskaAll: [$visible, $expired])
            ->extractHiddenAttachmentUrls();

        self::assertSame(['https://terlicko.cz/uploads/stara.pdf' => true], $hidden);
    }

    public function testAttachedFileGetsParentTitleAndDates(): void
    {
        $extractor = $this->extractor(uredniDeskaVisible: [$this->notice('Rozpočet 2027', 'rozpocet', '/uploads/rozpocet_2027.pdf')]);
        $parents = $extractor->buildFileParents($extractor->extractUredniDeska());

        $file = $extractor->describeFile('pdf', 'https://terlicko.cz/uploads/rozpocet_2027.pdf', 'rozpocet_2027.pdf', null, new DateTimeImmutable('2026-10-01'), $parents);
        self::assertSame('Rozpočet 2027 – Rozpočet 2027 příloha', $file['title']);
        self::assertSame([
            'type' => 'pdf',
            'published_at' => '2026-11-01',
            'valid_until' => '2026-12-31',
            'event_date' => null,
            'url' => 'https://terlicko.cz/uploads/rozpocet_2027.pdf',
            'parent_title' => 'Rozpočet 2027',
        ], $file['metadata']->toArray());

        $loose = $extractor->describeFile('pdf', 'https://terlicko.cz/uploads/jiny.pdf', 'jiny.pdf', null, new DateTimeImmutable('2026-10-01'), $parents);
        self::assertSame('jiny', $loose['title']);
        self::assertNull($loose['metadata']->parentTitle);
        self::assertSame('2026-10-01', $loose['metadata']->toArray()['published_at']);
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $uredniDeskaVisible
     * @param null|list<array<string, mixed>> $uredniDeskaAll
     * @param list<array<string, mixed>> $faq
     */
    private function extractor(array $events = [], array $uredniDeskaVisible = [], null|array $uredniDeskaAll = null, array $faq = [], int $faqStatus = 200): AiContentExtractor
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use ($events, $uredniDeskaVisible, $uredniDeskaAll, $faq, $faqStatus): MockResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            /** @var array<string, mixed> $filters */
            $filters = $query['filters'] ?? [];

            if ($path === '/api/terka-faqs') {
                $this->faqFilters[] = $filters;
                if ($faqStatus !== 200) {
                    return new MockResponse('{"error":{"status":403,"name":"ForbiddenError"}}', ['http_code' => $faqStatus]);
                }
            }

            $data = match ($path) {
                '/api/terka-faqs' => $faq,
                '/api/kalendar-akcis' => $events,
                '/api/uredni-deskas' => $this->uredniDeskaResponse($filters, $uredniDeskaVisible, $uredniDeskaAll ?? $uredniDeskaVisible),
                default => [],
            };

            return new MockResponse(json_encode(['data' => $data], JSON_THROW_ON_ERROR));
        }, 'http://strapi');

        $strapiContent = new StrapiContent(
            new StrapiApiClient($httpClient, new TagAwareAdapter(new ArrayAdapter())),
            new MockClock('2026-11-30 12:00:00'),
        );

        return new AiContentExtractor($strapiContent, new StrapiLinkHelper($strapiContent), new ContentNormalizer());
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<array<string, mixed>> $visible
     * @param list<array<string, mixed>> $all
     * @return list<array<string, mixed>>
     */
    private function uredniDeskaResponse(array $filters, array $visible, array $all): array
    {
        $this->uredniDeskaFilters[] = $filters;

        return isset($filters['Zobrazovat']) ? $visible : $all;
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $name, null|string $slug, string $date, null|string $dateTo = null, null|string $description = null): array
    {
        return [
            'Datum' => $date,
            'Datum_do' => $dateTo,
            'Nazev' => $name,
            'slug' => $slug,
            'Poradatel' => 'Obec Těrlicko',
            'Misto_konani' => null,
            'Popis' => $description,
            'Fotka_detail' => null,
            'Video_youtube' => null,
            'Galerie' => null,
            'Dokumenty' => null,
        ];
    }

    /**
     * Strapi REST shape of a published "Terka – otázky a odpovědi" entry
     *
     * @return array{documentId: string, Otazka: string, Odpoved: string, Klicova_slova: null|string, Kategorie: null|string, Platnost_do: null|string, Zdroj_url: null|string, publishedAt: null|string}
     */
    private function faq(string $documentId, string $question, string $answer, null|string $keywords, null|string $validUntil, null|string $source): array
    {
        return [
            'documentId' => $documentId,
            'Otazka' => $question,
            'Odpoved' => $answer,
            'Klicova_slova' => $keywords,
            'Kategorie' => 'Poplatky a platby',
            'Platnost_do' => $validUntil,
            'Zdroj_url' => $source,
            'publishedAt' => '2026-11-20T09:00:00.000Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notice(string $title, string $slug, string $fileUrl): array
    {
        return [
            'Nadpis' => $title,
            'Datum_zverejneni' => '2026-11-01',
            'Datum_stazeni' => '2026-12-31',
            'Popis' => 'Popis dokumentu.',
            'Zodpovedna_osoba' => null,
            'Soubory' => [[
                'name' => basename($fileUrl),
                'caption' => $title . ' příloha',
                'url' => $fileUrl,
                'size' => '120',
                'ext' => '.pdf',
            ]],
            'slug' => $slug,
            'Ikonka' => null,
            'Uvodni_obrazek' => null,
            'categories' => [],
        ];
    }
}
