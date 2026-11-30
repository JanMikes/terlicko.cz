<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Strapi;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\Exception\ClientException;
use Terlicko\Web\Value\Content\Data\AktualitaData;
use Terlicko\Web\Value\Content\Data\FooterData;
use Terlicko\Web\Value\Content\Data\HomepageData;
use Terlicko\Web\Value\Content\Data\KalendarAkciData;
use Terlicko\Web\Value\Content\Data\KategorieUredniDesky;
use Terlicko\Web\Value\Content\Data\KategorieUredniDeskyData;
use Terlicko\Web\Value\Content\Data\MenuData;
use Terlicko\Web\Value\Content\Data\SekceData;
use Terlicko\Web\Value\Content\Data\UredniDeskaData;
use Terlicko\Web\Value\Content\Exception\NotFound;
use Terlicko\Web\Value\Content\Data\ClovekData;
use Terlicko\Web\Value\Content\Data\DlazdiceData;
use Terlicko\Web\Value\Content\Data\FileData;
use Terlicko\Web\Value\Content\Data\ImageData;
use Terlicko\Web\Value\Content\Data\TagData;
use Terlicko\Web\Value\Content\Data\TerkaFaqData;

/**
 * @phpstan-import-type AktualitaDataArray from AktualitaData
 * @phpstan-import-type ClovekDataArray from ClovekData
 * @phpstan-import-type DlazdiceDataArray from DlazdiceData
 * @phpstan-import-type FileDataArray from FileData
 * @phpstan-import-type ImageDataArray from ImageData
 * @phpstan-import-type MenuDataArray from MenuData
 * @phpstan-import-type SekceDataArray from SekceData
 * @phpstan-import-type TagDataArray from TagData
 * @phpstan-import-type UredniDeskaDataArray from UredniDeskaData
 * @phpstan-import-type KategorieUredniDeskyDataArray from KategorieUredniDeskyData
 * @phpstan-import-type KalendarAkciDataArray from KalendarAkciData
 * @phpstan-import-type HomepageDataArray from HomepageData
 * @phpstan-import-type FooterDataArray from FooterData
 * @phpstan-import-type TerkaFaqDataArray from TerkaFaqData
 */
readonly final class StrapiContent
{
    public function __construct(
        private StrapiApiClient $strapiClient,
        private ClockInterface $clock,
    ) {}

    /**
     * @return array<string, SekceData>
     */
    public function getSectionSlugs(): array
    {
        /** @var array{data: array<SekceDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('sekces', populateLevel: 2, pagination: ['limit' => 500, 'start' => 0]);

        $data = [];

        foreach ($strapiResponse['data'] as $sekceData) {
            $data[$sekceData['slug']] = SekceData::createFromStrapiResponseWithoutComponents($sekceData);
        }

        return $data;
    }

    /**
     * @param null|string|array<string> $tag
     * @return array<AktualitaData>
     */
    public function getAktualityData(int|null $limit = null, null|array|string $tag = null): array
    {
        // Default pagination to get all records if no limit specified
        $pagination = [
            'limit' => $limit ?? 500,
            'start' => 0,
        ];

        $filters = [
            'Zobrazovat' => ['$eq' => true],

        ];

        if (is_string($tag)) {
           $filters['tags'] = ['slug' => ['$eq' => $tag]];
        }

        if (is_array($tag)) {
            foreach ($tag as $tagName) {
                $filters['tags']['slug']['$in'][] = $tagName;
            }
        }

        /** @var array{data: array<AktualitaDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('aktualities',
            filters: $filters,
            pagination: $pagination,
            sort: [
                'Datum_zverejneni:desc',
                'createdAt:desc',
                'id:desc',
            ]);

        return AktualitaData::createManyFromStrapiResponse($strapiResponse['data']);
    }

    public function getAktualitaData(string $slug): AktualitaData
    {
        /** @var array{data: array<AktualitaDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('aktualities',
            filters: [
                'Zobrazovat' => ['$eq' => true],
                'slug' => ['$eq' => $slug]
            ]);

        return AktualitaData::createFromStrapiResponse(
            $strapiResponse['data'][0] ?? throw new NotFound
        );
    }

    /**
     * @param string|array<string>|null $category
     * @return array<UredniDeskaData>
     */
    public function getUredniDeskyData(
        string|array|null $category = null,
        int|null $limit = null,
        int|null $year = null,
        bool $shouldHideIfExpired = false
    ): array {
        $now = $this->clock->now();
        $filters = [];

        if ($shouldHideIfExpired === true) {
            $filters = [
                'Zobrazovat' => ['$eq' => true],
                '$or' => [
                    ['Datum_stazeni' => ['$null' => true]],
                    ['Datum_stazeni' => ['$gte' => $now->format('Y-m-d')]],
                ],
            ];
        }

        if ($year !== null) {
            $filters['Datum_zverejneni'] = [
                '$gte' => $year . '-01-01',
                '$lte' => $year . '-12-31',
            ];
        }

        if (is_string($category)) {
            $filters['categories'] = ['slug' => ['$eq' => $category]];
        }

        if (is_array($category)) {
            foreach ($category as $categoryName) {
                $filters['categories']['slug']['$in'][] = $categoryName;
            }
        }

        // Default pagination to get all records if no limit specified
        $pagination = [
            'limit' => $limit ?? 1000,
            'start' => 0,
        ];

        /** @var array{data: array<UredniDeskaDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('uredni-deskas',
            filters: $filters,
            pagination: $pagination,
            sort: ['Datum_zverejneni:desc', 'id:desc'],
        );

        return UredniDeskaData::createManyFromStrapiResponse($strapiResponse['data']);
    }

    /**
     * @param string|array<string>|null $category
     */
    public function getUredniDeskaFirstYear(
        string|array|null $category = null,
    ): null|int {
        $filters = [];

        if (is_string($category)) {
            $filters['categories'] = ['slug' => ['$eq' => $category]];
        }

        if (is_array($category)) {
            foreach ($category as $categoryName) {
                $filters['categories']['slug']['$in'][] = $categoryName;
            }
        }

        $pagination = [
            'limit' => 1,
            'start' => 0,
        ];

        /** @var array{data: array<UredniDeskaDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('uredni-deskas',
            filters: $filters,
            pagination: $pagination,
            sort: ['Datum_zverejneni:asc'],
        );

        $deska = UredniDeskaData::createManyFromStrapiResponse($strapiResponse['data']);

        if (count($deska) > 0) {
            return (int) $deska[0]->Datum_zverejneni->format('Y');
        }

        return null;
    }

    /**
     * @param string|array<string>|null $category
     */
    public function getUredniDeskaLastYear(
        string|array|null $category = null,
    ): null|int {
        $filters = [];

        if (is_string($category)) {
            $filters['categories'] = ['slug' => ['$eq' => $category]];
        }

        if (is_array($category)) {
            foreach ($category as $categoryName) {
                $filters['categories']['slug']['$in'][] = $categoryName;
            }
        }

        $pagination = [
            'limit' => 1,
            'start' => 0,
        ];

        /** @var array{data: array<UredniDeskaDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('uredni-deskas',
            filters: $filters,
            pagination: $pagination,
            sort: ['Datum_zverejneni:desc'],
        );

        $deska = UredniDeskaData::createManyFromStrapiResponse($strapiResponse['data']);

        if (count($deska) > 0) {
            return (int) $deska[0]->Datum_zverejneni->format('Y');
        }

        return null;
    }

    public function getUredniDeskaData(string $slug): UredniDeskaData
    {
        /** @var array{data: array<UredniDeskaDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('uredni-deskas',
            filters: [
                'slug' => ['$eq' => $slug],
            ]);

        return UredniDeskaData::createFromStrapiResponse(
            $strapiResponse['data'][0] ?? throw new NotFound
        );
    }

    /**
     * @return array<KategorieUredniDeskyData>
     */
    public function getKategorieUredniDesky(): array
    {
        /** @var array{data: array<KategorieUredniDeskyDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('kategorie-uredni-deskies');

        return KategorieUredniDeskyData::createManyFromStrapiResponse($strapiResponse['data']);
    }

    /**
     * @return array<TagData>
     */
    public function getTagy(): array
    {
        /** @var array{data: array<TagDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('tagies', sort: ['rank']);

        return TagData::createManyFromStrapiResponse($strapiResponse['data']);
    }

    /**
     * @return array<MenuData>
     */
    public function getMenu(): array
    {
        /** @var array{data: array<MenuDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('menus', sort: ['Poradi']);

        return MenuData::createManyFromStrapiResponse($strapiResponse['data']);
    }

    public function getSekceData(string $slug): SekceData
    {
        /** @var array{data: array<SekceDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('sekces',
            populateLevel: 6,
            filters: [
            'slug' => ['$eq' => $slug]
        ]);

        return SekceData::createFromStrapiResponse(
            $strapiResponse['data'][0] ?? throw new NotFound
        );
    }

    /**
     * @return array<KalendarAkciData>
     */
    public function getRecentKalendarAkciData(): array
    {
        /** @var array{data: array<KalendarAkciDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('kalendar-akcis',
            populateLevel: 5,
            filters: [
                'Datum' => [
                    '$gte' => $this->clock->now()->format('Y-m-d'),
                ],
            ],
            pagination: [
                'limit' => 6,
                'start' => 0,
            ],
            sort: ['Datum']
        );

        return KalendarAkciData::createManyFromStrapiResponse(
            $strapiResponse['data']
        );
    }

    /**
     * @return array<KalendarAkciData>
     */
    public function getKalendarAkciData(int|null $year = null, int|null $month = null): array
    {
        if ($year !== null && $month !== null) {
            $firstDayOfMonth = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
                ->format('Y-m-d');

            $lastDayOfMonth = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
                ->modify('last day of this month')
                ->format('Y-m-d');

            $filters = [
                '$or' => [
                    [
                        'Datum' => [
                            '$gte' => $firstDayOfMonth,
                            '$lte' => $lastDayOfMonth,
                        ],
                    ],
                    [
                        'Datum_do' => [
                            '$gte' => $firstDayOfMonth,
                            '$lte' => $lastDayOfMonth,
                        ],
                    ],
                    [
                        'Datum' => [
                            '$lt' => $firstDayOfMonth,
                        ],
                        'Datum_do' => [
                            '$gt' => $lastDayOfMonth,
                        ],
                    ],
                ],
            ];
        } else {
            $filters = [
                'Datum' => [
                    '$gte' => $this->clock->now()->format('Y-m-d'),
                ],
            ];
        }

        /** @var array{data: array<KalendarAkciDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('kalendar-akcis',
            populateLevel: 5,
            filters: $filters,
            sort: ['Datum'],
            pagination: ['limit' => 1000, 'start' => 0], // Strapi's default page (100) silently truncated the list
        );

        return KalendarAkciData::createManyFromStrapiResponse(
            $strapiResponse['data']
        );
    }

    public function getDetailAkceData(string $slug): KalendarAkciData
    {
        /** @var array{data: array<KalendarAkciDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('kalendar-akcis',
            populateLevel: 5,
            filters: [
                'slug' => ['$eqi' => $slug],
            ]
        );

        return KalendarAkciData::createFromStrapiResponse(
            $strapiResponse['data'][0] ?? throw new NotFound
        );
    }

    public function getHomepageData(): null|HomepageData
    {
        try {
            /** @var array{data: HomepageDataArray} $strapiResponse */
            $strapiResponse = $this->strapiClient->getApiResource('homepage', populateLevel: 6);
        } catch (ClientException $exception) {
            if ($exception->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw $exception;
        }

        return HomepageData::createFromStrapiResponse(
            $strapiResponse['data']
        );
    }

    public function getFooterData(): null|FooterData
    {
        try {
            /** @var array{data: FooterDataArray} $strapiResponse */
            $strapiResponse = $this->strapiClient->getApiResource('paticka', populateLevel: 7);
        } catch (ClientException $exception) {
            if ($exception->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw $exception;
        }

        return FooterData::createFromStrapiResponse(
            $strapiResponse['data']
        );
    }

    /**
     * Published, non-expired curated answers for the AI assistant (never shown on the web).
     * Strapi REST returns only published entries by default (draft & publish).
     *
     * @return array<TerkaFaqData>
     */
    public function getTerkaFaqData(): array
    {
        /** @var array{data: array<TerkaFaqDataArray>} $strapiResponse */
        $strapiResponse = $this->strapiClient->getApiResource('terka-faqs',
            populateLevel: 1,
            filters: [
                '$or' => [
                    ['Platnost_do' => ['$null' => true]],
                    ['Platnost_do' => ['$gte' => $this->clock->now()->format('Y-m-d')]],
                ],
            ],
            pagination: [
                'limit' => 1000,
                'start' => 0,
            ],
            sort: ['id:asc'],
        );

        return TerkaFaqData::createManyFromStrapiResponse($strapiResponse['data']);
    }
}
