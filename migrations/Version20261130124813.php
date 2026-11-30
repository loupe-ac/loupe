<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130124813 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Close the discovery cards that are still open, and fail each old run that has no work';
    }

    public function up(Schema $schema): void
    {
        // An instance that skipped the previous release has runs that its minute task never gave new work.
        // A revision has no work while its message waits, so the queue row keeps its run live.
        $this->addSql(<<<'SQL'
            UPDATE discovery_runs d SET state = 'failed', failure_reason = 'request-failed', ended_at = NOW() AT TIME ZONE 'UTC'
            WHERE d.card_id IS NOT NULL AND d.state IN ('requested', 'revising')
              AND NOT EXISTS (
                SELECT 1 FROM work_requests w
                WHERE w.subject_type = 'discovery' AND w.subject_id = d.id AND w.state IN ('open', 'claimed')
              )
              AND NOT (d.state = 'revising' AND EXISTS (
                SELECT 1 FROM messenger_messages m
                WHERE m.queue_name = 'jobs' AND m.body LIKE '%RequestDiscoveryRevision%' AND m.body LIKE '%' || d.id || '%'
              ))
            SQL);

        // A board with no terminal column keeps its cards. The previous image maps card_id, so the column stays.
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE discovery_open_cards ON COMMIT DROP AS
            SELECT c.id AS card_id, c.column_id AS source_id, target.id AS target_id
            FROM board_cards c
            JOIN board_columns source ON source.id = c.column_id AND NOT source.terminal
            JOIN LATERAL (
                SELECT id FROM board_columns WHERE project_id = c.project_id AND terminal ORDER BY position, id LIMIT 1
            ) target ON TRUE
            WHERE EXISTS (SELECT 1 FROM discovery_runs d WHERE d.card_id = c.id)
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE board_cards c
            SET column_id = m.target_id, position = 0, completed_at = NOW() AT TIME ZONE 'UTC', completions = c.completions + 1,
                updated_at = NOW() AT TIME ZONE 'UTC', arrived_in_session = FALSE, left_backlog = TRUE
            FROM discovery_open_cards m
            WHERE c.id = m.card_id
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE board_cards c SET position = ranked.rank
            FROM (
                SELECT id, row_number() OVER (PARTITION BY column_id ORDER BY position, created_at, id) - 1 AS rank
                FROM board_cards
                WHERE column_id IN (SELECT source_id FROM discovery_open_cards)
            ) ranked
            WHERE c.id = ranked.id AND c.position <> ranked.rank
            SQL);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        // The cards stay closed and the failed runs stay failed.
    }
}
