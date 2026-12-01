<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201003151 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Create the episodes of the expiry notices of bridge account logins';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inbox_account_login_expiries (id UUID NOT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, bridge_id UUID NOT NULL, account VARCHAR(40) NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, project_id UUID NOT NULL, item_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_399050DF166D1F9C ON inbox_account_login_expiries (project_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_399050DF126F525E ON inbox_account_login_expiries (item_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_inbox_account_login_expiries_open_account ON inbox_account_login_expiries (project_id, bridge_id, account) WHERE (ended_at IS NULL)');
        $this->addSql('ALTER TABLE inbox_account_login_expiries ADD CONSTRAINT FK_399050DF166D1F9C FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inbox_account_login_expiries ADD CONSTRAINT FK_399050DF126F525E FOREIGN KEY (item_id) REFERENCES inbox_items (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inbox_account_login_expiries DROP CONSTRAINT FK_399050DF166D1F9C');
        $this->addSql('ALTER TABLE inbox_account_login_expiries DROP CONSTRAINT FK_399050DF126F525E');
        $this->addSql('DROP TABLE inbox_account_login_expiries');
    }
}
