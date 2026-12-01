<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130143415 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Add the login alerts of bridge accounts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inbox_account_logins (id UUID NOT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, bridge_id UUID NOT NULL, account VARCHAR(40) NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, project_id UUID NOT NULL, item_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_F61CA62F166D1F9C ON inbox_account_logins (project_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F61CA62F126F525E ON inbox_account_logins (item_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_inbox_account_logins_open_account ON inbox_account_logins (project_id, bridge_id, account) WHERE (ended_at IS NULL)');
        $this->addSql('ALTER TABLE inbox_account_logins ADD CONSTRAINT FK_F61CA62F166D1F9C FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inbox_account_logins ADD CONSTRAINT FK_F61CA62F126F525E FOREIGN KEY (item_id) REFERENCES inbox_items (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE inbox_items ADD account_login BOOLEAN DEFAULT false NOT NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE inbox_account_logins');
        $this->addSql('ALTER TABLE inbox_items DROP account_login');
    }
}
