<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Module\Board\Entity\Card;
use App\Module\Project\Entity\Project;
use App\Module\Readiness\Entity\DiscoveryRunState;
use App\Tests\Module\Readiness\DiscoveryScenario;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261130124813;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

require_once __DIR__.'/../../migrations/Version20261130124813.php';

final class DiscoveryCardsCloseMigrationTest extends KernelTestCase
{
    use DiscoveryScenario;

    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->project = $this->workflowProject('discovery-close-cards');
    }

    /** @return iterable<string, array{DiscoveryRunState}> */
    public static function states(): iterable
    {
        foreach (DiscoveryRunState::cases() as $state) {
            yield $state->value => [$state];
        }
    }

    #[DataProvider('states')]
    public function test_the_open_card_of_a_run_moves_to_the_first_terminal_column(DiscoveryRunState $state): void
    {
        $first = $this->card($this->project);
        $moving = $this->card($this->project);
        $last = $this->card($this->project);
        foreach ([$first, $moving, $last] as $position => $card) {
            $card->position = $position;
        }
        $this->discoveryRun($this->project, $state, card: $moving);

        $this->migrate();

        $terminal = $this->em()->getConnection()->fetchOne('SELECT slug FROM board_columns WHERE project_id = ? AND terminal ORDER BY position, id LIMIT 1', [(string) $this->project->id]);
        $row = $this->columnOf($moving);
        self::assertSame([$terminal, 0, 1, true], [$row['slug'], $row['position'], $row['completions'], $row['left_backlog']]);
        self::assertNotNull($row['completed_at']);
        // The column it left keeps ranks with no gaps.
        self::assertSame([0, 1], [$this->columnOf($first)['position'], $this->columnOf($last)['position']]);
        self::assertSame(['backlog', null], [$this->columnOf($first)['slug'], $this->columnOf($first)['completed_at']]);
    }

    public function test_a_card_in_a_terminal_column_keeps_its_completion(): void
    {
        $card = $this->card($this->project, 'done');
        $this->discoveryRun($this->project, DiscoveryRunState::Done, card: $card);
        $this->em()->getConnection()->executeStatement("UPDATE board_cards SET completed_at = '2026-10-01 08:00:00', completions = 1 WHERE id = ?", [(string) $card->id]);
        $before = $this->columnOf($card);

        $this->migrate();

        self::assertSame($before, $this->columnOf($card));
    }

    /** @return array{slug: string, position: int, completions: int, left_backlog: bool, completed_at: ?string} */
    private function columnOf(Card $card): array
    {
        /** @var array{slug: string, position: int, completions: int, left_backlog: bool, completed_at: ?string} $row */
        $row = $this->em()->getConnection()->fetchAssociative(
            'SELECT col.slug, c.position, c.completions, c.left_backlog, c.completed_at FROM board_cards c JOIN board_columns col ON col.id = c.column_id WHERE c.id = ?',
            [(string) $card->id],
        );

        return $row;
    }

    private function migrate(): void
    {
        $this->em()->flush();
        $connection = $this->em()->getConnection();
        $migration = new Version20261130124813($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
