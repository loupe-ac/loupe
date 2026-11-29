<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129101050 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Store the repository entry rows of a bridge, and create the notices of their waiting changes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inbox_repository_entry_changes (id UUID NOT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, bridge_owner_id UUID NOT NULL, bridge_id UUID NOT NULL, pending_blob VARCHAR(64) NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, branch VARCHAR(255) NOT NULL, confirmed_blob VARCHAR(64) NOT NULL, diff TEXT NOT NULL, diff_truncated BOOLEAN NOT NULL, project_id UUID NOT NULL, item_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_5FC2CDCD166D1F9C ON inbox_repository_entry_changes (project_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5FC2CDCD126F525E ON inbox_repository_entry_changes (item_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_inbox_repository_entry_changes_open ON inbox_repository_entry_changes (project_id, bridge_owner_id, bridge_id) WHERE (ended_at IS NULL)');
        $this->addSql('ALTER TABLE inbox_repository_entry_changes ADD CONSTRAINT FK_5FC2CDCD166D1F9C FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inbox_repository_entry_changes ADD CONSTRAINT FK_5FC2CDCD126F525E FOREIGN KEY (item_id) REFERENCES inbox_items (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bridges ADD repository_entries JSON DEFAULT NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inbox_repository_entry_changes DROP CONSTRAINT FK_5FC2CDCD166D1F9C');
        $this->addSql('ALTER TABLE inbox_repository_entry_changes DROP CONSTRAINT FK_5FC2CDCD126F525E');
        $this->addSql('DROP TABLE inbox_repository_entry_changes');
        $this->addSql('ALTER TABLE bridges DROP repository_entries');
    }
}
