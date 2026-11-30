<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Terlicko\Web\Services\Strapi\StrapiApiClient;

/**
 * Unknown URLs must answer 404 directly (no redirect to "#") and the error pages
 * must render inside the normal site layout: header with the main menu, helpful links, footer.
 */
final class ErrorPageTest extends WebTestCase
{
    private const array HELPFUL_LINKS = [
        'Úvod' => '/',
        'Aktuality' => '/aktuality',
        'Úřední deska' => '/uredni-deska',
        'Kalendář akcí' => '/kalendar-akci',
        'Kontakty' => '/kontakty',
        'Mapa stránek' => '/mapa-stranek',
    ];

    public function testUnknownPathAnswers404WithoutRedirect(): void
    {
        $client = $this->createClientWithStrapi();
        $client->request('GET', '/neexistuje-xyz');

        $response = $client->getResponse();
        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->headers->has('Location'));
    }

    public function testUnknownNestedPathAnswers404WithoutRedirect(): void
    {
        $client = $this->createClientWithStrapi();
        $client->request('GET', '/obecni-urad/neexistuje');

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertFalse($client->getResponse()->headers->has('Location'));
    }

    public function testNotFoundPageHasSiteLayoutWithMenuAndHelpfulLinks(): void
    {
        $client = $this->createClientWithStrapi();
        $crawler = $client->request('GET', '/sitemap.xml');

        self::assertSame(404, $client->getResponse()->getStatusCode());

        // Normal site header with the main menu from Strapi
        self::assertCount(1, $crawler->filter('header #mainNavbar'));
        self::assertSame(['Obecní úřad', 'Kontakty'], $crawler->filter('#mainNavbar .nav-item a')->each(
            static fn ($link): string => trim($link->text()),
        ));
        self::assertSame('/obecni-urad', $crawler->filter('#mainNavbar .nav-item a')->first()->attr('href'));

        self::assertSame('Stránka nenalezena', trim($crawler->filter('main h1')->text()));
        self::assertStringContainsString('Stránka nenalezena', $crawler->filter('title')->text());
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex"]'));

        $this->assertHelpfulLinks($client);

        // Terka hint opens the chat modal
        self::assertCount(1, $crawler->filter('main [data-bs-target="#aiChatModal"]'));
        self::assertCount(1, $crawler->filter('footer'));
    }

    public function testKnownSectionRenders(): void
    {
        $client = $this->createClientWithStrapi();
        $crawler = $client->request('GET', '/obecni-urad');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame('Obecní úřad', trim($crawler->filter('main h1')->text()));
    }

    public function testKnownNestedSectionRenders(): void
    {
        $client = $this->createClientWithStrapi();
        $client->request('GET', '/obecni-urad/zastupitelstvo');

        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testKnownSectionOnWrongPathRedirectsToCanonicalPath(): void
    {
        $client = $this->createClientWithStrapi();
        $client->request('GET', '/zastupitelstvo');

        self::assertSame(301, $client->getResponse()->getStatusCode());
        self::assertSame('/obecni-urad/zastupitelstvo', $client->getResponse()->headers->get('Location'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownDetailPages(): iterable
    {
        yield 'aktualita' => ['/aktualita/neexistuje-xyz'];
        yield 'úřední deska' => ['/uredni-deska/dokument/neexistuje-xyz'];
        yield 'kalendář akcí' => ['/kalendar-akci/neexistuje-xyz'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unknownDetailPages')]
    public function testDetailWithUnknownSlugAnswers404(string $url): void
    {
        $client = $this->createClientWithStrapi();
        $crawler = $client->request('GET', $url);

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertFalse($client->getResponse()->headers->has('Location'));
        self::assertSame('Stránka nenalezena', trim($crawler->filter('main h1')->text()));
    }

    public function testErrorPageRendersEvenWhenStrapiIsDown(): void
    {
        $client = $this->createClientWithStrapi(strapiDown: true);
        $crawler = $client->request('GET', '/obecni-urad');

        self::assertSame(500, $client->getResponse()->getStatusCode());
        self::assertSame('Něco se pokazilo', trim($crawler->filter('main h1')->text()));

        // Header is there, the menu is just empty
        self::assertCount(1, $crawler->filter('header #mainNavbar'));
        self::assertCount(0, $crawler->filter('#mainNavbar .nav-item'));
        self::assertCount(1, $crawler->filter('footer'));

        $this->assertHelpfulLinks($client);
    }

    private function assertHelpfulLinks(KernelBrowser $client): void
    {
        $links = [];

        foreach ($client->getCrawler()->filter('main .error-page-links a') as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            $title = $link->getElementsByTagName('span')->item(0)?->textContent;
            self::assertNotNull($title);
            $links[trim($title)] = $link->getAttribute('href');
        }

        self::assertSame(self::HELPFUL_LINKS, $links);
    }

    private function createClientWithStrapi(bool $strapiDown = false): KernelBrowser
    {
        // Debug off, so the custom error templates are rendered (like on prod)
        $client = static::createClient(['debug' => false]);
        $client->disableReboot();

        $httpClient = new MockHttpClient(static function (string $method, string $url) use ($strapiDown): MockResponse {
            if ($strapiDown) {
                throw new TransportException('Strapi is down');
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if ($path === '/api/paticka') {
                return new MockResponse('{}', ['http_code' => 404]);
            }

            $data = match ($path) {
                '/api/menus' => [
                    self::menuItem('Obecní úřad', 'obecni-urad'),
                    self::menuItem('Kontakty', 'kontakty'),
                ],
                '/api/sekces' => self::sections($query),
                default => [],
            };

            return new MockResponse(json_encode(['data' => $data], JSON_THROW_ON_ERROR));
        }, 'http://strapi');

        static::getContainer()->set(
            StrapiApiClient::class,
            new StrapiApiClient($httpClient, new TagAwareAdapter(new ArrayAdapter())),
        );

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    private static function menuItem(string $title, string $sectionSlug): array
    {
        return [
            'Nadpis' => $title,
            'Odkaz' => ['sekce' => ['slug' => $sectionSlug], 'URL' => null, 'Kotva' => null, 'Soubor' => null],
        ];
    }

    /**
     * @param array<mixed> $query
     * @return list<array<string, mixed>>
     */
    private static function sections(array $query): array
    {
        $sections = [
            self::section(1, 'Obecní úřad', 'obecni-urad', null),
            self::section(2, 'Kontakty', 'kontakty', null),
            self::section(3, 'Zastupitelstvo', 'zastupitelstvo', 'obecni-urad'),
        ];

        $filters = $query['filters'] ?? null;
        $slug = is_array($filters) && is_array($filters['slug'] ?? null) ? ($filters['slug']['$eq'] ?? null) : null;

        if ($slug === null) {
            return $sections;
        }

        return array_values(array_filter($sections, static fn (array $section): bool => $section['slug'] === $slug));
    }

    /**
     * @return array<string, mixed>
     */
    private static function section(int $id, string $title, string $slug, null|string $parentSlug): array
    {
        return [
            'id' => $id,
            'Nazev' => $title,
            'slug' => $slug,
            'Meta_description' => $title,
            'Komponenty' => [],
            'parent' => $parentSlug === null ? null : ['slug' => $parentSlug],
        ];
    }
}
