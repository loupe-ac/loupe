<?php

declare(strict_types=1);

namespace App\Tests\Module\Bridge\Repository;

use App\Module\Bridge\Repository\BridgeRepository;
use App\Tests\Module\Bridge\BridgeScenario;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class BridgeRepositoryTest extends KernelTestCase
{
    use BridgeScenario;

    public function test_it_names_each_project_once_that_a_bridge_with_a_login_failing_account_follows(): void
    {
        self::bootKernel();
        $em = $this->em();
        $owner = $this->user($em, 'login-failing-projects@example.com');
        [$first, $second, $ready, $otherCause, $staleCause, $none] = array_map(static fn (): string => (string) Uuid::v7(), range(1, 6));
        $expired = ['name' => 'work', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'cause' => 'login'];
        $healthy = ['name' => 'spare', 'harness' => 'claude', 'state' => 'ready', 'reason' => null];
        $this->seedBridge($em, $owner, projects: [$first, $second], accounts: [$healthy, $expired]);
        $this->seedBridge($em, $owner, projects: [$second], accounts: [$expired]);
        $this->seedBridge($em, $owner, projects: [$ready], accounts: [$healthy]);
        $this->seedBridge($em, $owner, projects: [$otherCause], accounts: [['name' => 'work', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'not on PATH']]);
        $this->seedBridge($em, $owner, projects: [$staleCause], accounts: [['name' => 'work', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'cause' => 'login']]);
        $this->seedBridge($em, $owner, projects: [$none]);
        $this->seedBridge($em, $owner, projects: [], accounts: [$expired]);

        $repository = self::getContainer()->get(BridgeRepository::class);
        self::assertInstanceOf(BridgeRepository::class, $repository);

        $expected = [$first, $second];
        sort($expected);
        $found = $repository->findProjectIdsWithLoginFailingAccount();
        sort($found);
        self::assertSame($expected, $found);
    }

    public function test_it_names_each_project_once_that_a_bridge_with_a_login_expiring_by_the_moment_follows(): void
    {
        self::bootKernel();
        $em = $this->em();
        $owner = $this->user($em, 'login-expiring-projects@example.com');
        [$first, $second, $past, $later, $undated, $none] = array_map(static fn (): string => (string) Uuid::v7(), range(1, 6));
        $row = static fn (string $date): array => ['name' => 'work', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'loginExpiresAt' => $date];
        $undatedRow = ['name' => 'spare', 'harness' => 'claude', 'state' => 'ready', 'reason' => null];
        $this->seedBridge($em, $owner, projects: [$first, $second], accounts: [$undatedRow, $row('2026-12-04T12:00:00+00:00')]);
        $this->seedBridge($em, $owner, projects: [$second], accounts: [$row('2026-12-02T00:00:00+00:00')]);
        $this->seedBridge($em, $owner, projects: [$past], accounts: [$row('2025-01-01T00:00:00+00:00')]);
        $this->seedBridge($em, $owner, projects: [$later], accounts: [$row('2026-12-04T12:00:01+00:00')]);
        $this->seedBridge($em, $owner, projects: [$undated], accounts: [$undatedRow]);
        $this->seedBridge($em, $owner, projects: [$none]);
        $this->seedBridge($em, $owner, projects: [], accounts: [$row('2026-12-02T00:00:00+00:00')]);

        $repository = self::getContainer()->get(BridgeRepository::class);
        self::assertInstanceOf(BridgeRepository::class, $repository);

        $expected = [$first, $second, $past];
        sort($expected);
        // A moment with another offset names the same instant as the stored UTC form.
        $found = $repository->findProjectIdsWithAccountLoginExpiringBy(new \DateTimeImmutable('2026-12-04T07:00:00-05:00'));
        sort($found);
        self::assertSame($expected, $found);
    }
}
