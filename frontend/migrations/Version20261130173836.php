<?php

declare(strict_types=1);

namespace Terlicko\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Questions Terka could not answer, passed to the municipal office by e-mail (with consent).
 */
final class Version20261130173836 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'AI hand-off: questions passed to the municipal office with the citizen consent';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ai_handoffs (id UUID NOT NULL, email VARCHAR(254) NOT NULL, note TEXT DEFAULT NULL, status VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, conversation_id UUID NOT NULL, message_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_ai_handoffs_conversation ON ai_handoffs (conversation_id)');
        $this->addSql('CREATE INDEX idx_ai_handoffs_created ON ai_handoffs (created_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_ai_handoffs_message ON ai_handoffs (message_id)');
        $this->addSql('ALTER TABLE ai_handoffs ADD CONSTRAINT FK_DFF3A6919AC0396 FOREIGN KEY (conversation_id) REFERENCES ai_conversations (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE ai_handoffs ADD CONSTRAINT FK_DFF3A691537A1329 FOREIGN KEY (message_id) REFERENCES ai_messages (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_handoffs DROP CONSTRAINT FK_DFF3A6919AC0396');
        $this->addSql('ALTER TABLE ai_handoffs DROP CONSTRAINT FK_DFF3A691537A1329');
        $this->addSql('DROP TABLE ai_handoffs');
    }
}
