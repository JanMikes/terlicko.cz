<?php

declare(strict_types=1);

namespace Terlicko\Web\Components;

use Psr\Log\LoggerInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Terlicko\Web\Services\Strapi\StrapiContent;
use Terlicko\Web\Value\Content\Data\FooterData;

#[AsTwigComponent]
readonly final class Footer
{
    public function __construct(
        private StrapiContent $content,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Page chrome must never take the whole page down (especially the error page),
     * so when Strapi is unavailable the footer content is just left out.
     */
    public function getFooter(): null|FooterData
    {
        try {
            return $this->content->getFooterData();
        } catch (\Throwable $exception) {
            $this->logger->error('Could not load footer from Strapi: {message}', [
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return null;
        }
    }
}
