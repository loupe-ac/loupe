<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130232436 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Let a workflow rule state belong to a document, and add the document rule baselines';
    }

    // Additive only, because the old image writes card rows while this runs.
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE document_rule_baselines (id UUID NOT NULL, activated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, rule_id VARCHAR(100) NOT NULL, baseline_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_document_rule_baselines_rule ON document_rule_baselines (rule_id)');
        $this->addSql('ALTER TABLE workflow_rule_states ADD document_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ADD document_due_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ADD served_review_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ADD answered_version INT DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ADD outcome VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ADD reason VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ADD stop_cause VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE workflow_rule_states ALTER card_id DROP NOT NULL');
        $this->addSql('CREATE INDEX idx_workflow_rule_states_document_due_at ON workflow_rule_states (document_due_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_workflow_rule_states_document_rule ON workflow_rule_states (document_id, rule_id)');
        $this->addSql('ALTER TABLE workflow_rule_states ADD CONSTRAINT chk_workflow_rule_states_subject CHECK ((card_id IS NULL) <> (document_id IS NULL))');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM workflow_rule_states WHERE card_id IS NULL');
        $this->addSql('ALTER TABLE workflow_rule_states DROP CONSTRAINT chk_workflow_rule_states_subject');
        $this->addSql('DROP INDEX uniq_workflow_rule_states_document_rule');
        $this->addSql('DROP INDEX idx_workflow_rule_states_document_due_at');
        $this->addSql('ALTER TABLE workflow_rule_states DROP document_due_at');
        $this->addSql('ALTER TABLE workflow_rule_states DROP document_id');
        $this->addSql('ALTER TABLE workflow_rule_states DROP served_review_id');
        $this->addSql('ALTER TABLE workflow_rule_states DROP answered_version');
        $this->addSql('ALTER TABLE workflow_rule_states DROP outcome');
        $this->addSql('ALTER TABLE workflow_rule_states DROP reason');
        $this->addSql('ALTER TABLE workflow_rule_states DROP stop_cause');
        $this->addSql('ALTER TABLE workflow_rule_states ALTER card_id SET NOT NULL');
        $this->addSql('DROP TABLE document_rule_baselines');
    }
}
