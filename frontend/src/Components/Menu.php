<?php

declare(strict_types=1);

namespace Terlicko\Web\Components;

use Psr\Log\LoggerInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Terlicko\Web\Services\Strapi\StrapiContent;
use Terlicko\Web\Value\Content\Data\MenuData;

#[AsTwigComponent]
readonly final class Menu
{
    public function __construct(
        private StrapiContent $content,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Page chrome must never take the whole page down (especially the error page),
     * so when Strapi is unavailable the menu is just left out.
     *
     * @return array<MenuData>
     */
    public function getItems(): array
    {
        try {
            return $this->content->getMenu();
        } catch (\Throwable $exception) {
            $this->logger->error('Could not load menu from Strapi: {message}', [
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return [];
        }
    }
}
