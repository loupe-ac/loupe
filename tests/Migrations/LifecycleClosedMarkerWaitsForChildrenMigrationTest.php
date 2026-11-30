<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Module\Workflow\Command\BindWorkflowTemplateCommand;
use App\Module\Workflow\Template\ShippedTemplates;
use App\Module\Workflow\Template\TemplateVersion;
use App\Tests\Module\Workflow\Action\ActionScenario;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261130180839;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

require_once __DIR__.'/../../migrations/Version20261130180839.php';

final class LifecycleClosedMarkerWaitsForChildrenMigrationTest extends KernelTestCase
{
    use ActionScenario;

    public function test_a_lifecycle_binding_gets_the_closed_marker_that_waits_for_the_children_and_keeps_its_project_values_and_a_simple_binding_stays(): void
    {
        self::bootKernel();
        $lifecycle = $this->workflowProject('migration-closed-marker-children');
        $this->bindLifecycle($lifecycle);
        $simple = $this->workflowProject('migration-closed-marker-children-simple');
        $this->bindHandler()(new BindWorkflowTemplateCommand($simple, 'simple', []));
        $lifecycleId = ($lifecycle->id ?? throw new \LogicException('The project is not flushed.'))->toRfc4122();
        $simpleId = ($simple->id ?? throw new \LogicException('The project is not flushed.'))->toRfc4122();
        $connection = $this->em()->getConnection();
        $projectValues = [
            'epicBranch' => 'feature/epic-{number}',
            'settingValues' => ['epic-branches' => false],
            'approvalCoversConflictResolution' => false,
        ];
        $old = [...$this->definition($connection, $lifecycleId), ...$projectValues];
        foreach ($old['markers'] as $i => $marker) {
            if ('pull-requests-closed' === $marker['key']) {
                $old['markers'][$i]['when']['all'] = array_values(array_filter($marker['when']['all'], static fn (array $condition): bool => !\array_key_exists('card.children.finished', $condition)));
            }
        }
        $connection->executeStatement("UPDATE workflow_bindings SET template_version = 'old', definition = CAST(? AS JSONB) WHERE project_id = ?", [json_encode($old, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), $lifecycleId]);
        self::assertNotContains(['card.children.finished' => []], $this->closedMarkerConditions($connection, $lifecycleId));
        $bare = $this->workflowProject('migration-closed-marker-children-bare');
        $this->bindLifecycle($bare);
        $bareId = ($bare->id ?? throw new \LogicException('The project is not flushed.'))->toRfc4122();
        $connection->executeStatement("UPDATE workflow_bindings SET definition = definition - 'epicBranch' - 'settingValues' - 'approvalCoversConflictResolution' WHERE project_id = ?", [$bareId]);
        $simpleBefore = $this->binding($connection, $simpleId);

        $this->migrate($connection);
        $this->migrate($connection);

        $shipped = $this->service(ShippedTemplates::class)->source('lifecycle');
        self::assertContains(['card.children.finished' => []], $this->closedMarkerConditions($connection, $lifecycleId));
        self::assertEquals([...$shipped, ...$projectValues], $this->definition($connection, $lifecycleId));
        self::assertEquals(array_diff_key($shipped, $projectValues), $this->definition($connection, $bareId));
        self::assertSame(TemplateVersion::of($shipped), $this->binding($connection, $lifecycleId)['template_version']);
        self::assertSame($simpleBefore, $this->binding($connection, $simpleId));
    }

    /** @return list<array<string, mixed>> */
    private function closedMarkerConditions(Connection $connection, string $projectId): array
    {
        $marker = array_find($this->definition($connection, $projectId)['markers'], static fn (array $marker): bool => 'pull-requests-closed' === $marker['key']);
        self::assertNotNull($marker);

        return $marker['when']['all'];
    }

    private function migrate(Connection $connection): void
    {
        $migration = new Version20261130180839($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /** @return array<string, mixed> */
    private function binding(Connection $connection, string $projectId): array
    {
        $binding = $connection->fetchAssociative('SELECT template_key, template_version, definition FROM workflow_bindings WHERE project_id = ?', [$projectId]);
        self::assertIsArray($binding);

        return $binding;
    }

    /** @return array<string, mixed> */
    private function definition(Connection $connection, string $projectId): array
    {
        $definition = $this->binding($connection, $projectId)['definition'];
        self::assertIsString($definition);
        $decoded = json_decode($definition, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
