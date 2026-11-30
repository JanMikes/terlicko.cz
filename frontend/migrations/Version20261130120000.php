<?php

declare(strict_types=1);

namespace Terlicko\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Articles were indexed under /aktuality/<slug>, which is a 404 - the detail route is /aktualita/<slug>.
 * Renaming keeps the existing documents (instead of the next ai:ingest creating duplicates and
 * pruning the old ones, which would also trip the prune safety limit).
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'AI documents: fix article source URLs /aktuality/<slug> -> /aktualita/<slug>';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE ai_documents
            SET source_url = 'https://terlicko.cz/aktualita/' || substr(source_url, length('https://terlicko.cz/aktuality/') + 1)
            WHERE source_url LIKE 'https://terlicko.cz/aktuality/%'
              AND NOT EXISTS (
                  SELECT 1 FROM ai_documents d2
                  WHERE d2.source_url = 'https://terlicko.cz/aktualita/' || substr(ai_documents.source_url, length('https://terlicko.cz/aktuality/') + 1)
              )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE ai_documents
            SET source_url = 'https://terlicko.cz/aktuality/' || substr(source_url, length('https://terlicko.cz/aktualita/') + 1)
            WHERE source_url LIKE 'https://terlicko.cz/aktualita/%'
        SQL);
    }
}
