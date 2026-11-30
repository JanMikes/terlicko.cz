<?php

declare(strict_types=1);

namespace Terlicko\Web\Exceptions;

/**
 * An optional AI content source cannot be read yet (Strapi returns 403/404: content type
 * not deployed, or the API token lacks the permission). Its indexed documents must be
 * kept, not pruned, and the rest of the ingest must go on.
 */
final class AiSourceUnavailable extends \RuntimeException
{
}
