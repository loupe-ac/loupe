<?php

declare(strict_types=1);

namespace App\Tests\Module\Bridge\Controller;

use App\Mercure\ProjectTopicBuilder;
use App\Module\Account\Entity\User;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\BridgeAccountTryNow;
use App\Module\Bridge\Entity\BridgeClaimRefusal;
use App\Module\Bridge\ValueObject\CliInstallMethod;
use App\Module\Bridge\ValueObject\CliUpdateState;
use App\Module\Project\Entity\Project;
use App\Tests\Module\Bridge\BridgeScenario;
use App\Tests\Support\MercureCookies;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Uid\Uuid;

final class ListAgentsControllerTest extends WebTestCase
{
    use BridgeScenario;
    use MercureCookies;

    /** @param list<string> $expected */
    #[TestWith([1, 0, ['Healthy']])]
    #[TestWith([0, 1, ['Stale']])]
    #[TestWith([1, 1, ['Healthy', 'Stale']])]
    public function test_each_connection_status_uses_heartbeat_health(int $healthy, int $stale, array $expected): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-health@example.com');
        $project = $this->project($em, $owner, 'Health');
        for ($index = 0; $index < $healthy + $stale; ++$index) {
            $this->seedBridge($em, $owner, projects: [(string) $project->id], lastSeenAt: new \DateTimeImmutable($index < $healthy ? 'now' : '-1 day'));
        }
        $em->clear();
        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $statuses = $crawler->filter('[data-agent-connection-id] [data-agent-health]')->each(static fn ($chip): string => trim($chip->text()));
        sort($statuses);
        self::assertSame($expected, $statuses);
    }

    public function test_a_connection_the_server_refused_shows_the_chip_with_its_cause(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-refused@example.com');
        $project = $this->project($em, $owner, 'Refused');
        $refused = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '1.32.0');
        $healthy = $this->seedBridge($em, $owner, projects: [(string) $project->id]);
        $em->persist(new BridgeClaimRefusal(Uuid::v7(), $refused, $this->seedWorkRequest($em, $project), null));
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $chip = $crawler->filter('[data-agent-connection-id="'.$refused->id.'"] [data-agent-refused]');
        self::assertCount(1, $chip);
        self::assertStringContainsString('Cannot take work', $chip->text());
        self::assertStringContainsString('Run loupe update.', $chip->text());
        self::assertSame('loupe update', $chip->filter('code')->text());
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$healthy->id.'"] [data-agent-refused]'));
    }

    public function test_it_lists_only_connections_that_follow_the_project(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-owner@example.com');
        $project = $this->project($em, $owner, 'Crew');
        $matching = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: 'matching-version');
        $this->seedBridge($em, $owner, projects: [], cliVersion: 'other-version');
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-agent-connection-id="'.$matching->id.'"]'));
        self::assertStringContainsString('matching-version', $crawler->text());
        self::assertStringNotContainsString('other-version', $crawler->text());
    }

    public function test_a_connection_card_is_a_morph_anchor_with_an_id(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-anchor@example.com');
        $project = $this->project($em, $owner, 'Crew');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: 'anchor-version');
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"][data-morph-anchor]');
        self::assertCount(1, $card);
        self::assertSame('agent-connection-'.$bridge->id, $card->attr('id'));
    }

    public function test_a_commit_sha_version_shows_its_short_form(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-sha@example.com');
        $project = $this->project($em, $owner, 'Sha');
        $sha = '03cc8ba4f1e2d3c4b5a6978877665544332211aa';
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: $sha);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"]');
        self::assertStringContainsString('03cc8ba4', $card->text());
        self::assertStringNotContainsString($sha, $card->text());
    }

    #[TestWith(['2.2.0', 'current', null, 'Up to date'])]
    #[TestWith(['2.2.0', 'updating', '2.3.0', 'Updating'])]
    #[TestWith(['2.2.0', 'rolled-back', '2.3.0', 'Rolled back from 2.3.0'])]
    #[TestWith(['2.2.0', 'blocked', '2.3.0', 'Update blocked'])]
    #[TestWith(['2.2.0', 'off', null, null])]
    #[TestWith(['2.2.0', 'off', '2.3.0', 'Update available: 2.3.0'])]
    #[TestWith(['2.2.0', 'dev', null, null])]
    #[TestWith(['1.2.0', 'draining', null, 'Draining: needs ^2.0'])]
    #[TestWith(['2.2.0', 'draining', null, 'Draining: needs ^2.0'])]
    #[TestWith(['2.2.0', null, null, null])]
    #[TestWith(['3.0.0', 'current', null, 'Needs ^2.0'])]
    #[TestWith(['1.2.0', 'current', null, 'Needs ^2.0'])]
    #[TestWith(['03cc8ba4f1e2d3c4b5a6978877665544332211aa', 'dev', null, 'Needs ^2.0'])]
    public function test_the_update_chip_follows_the_version_and_the_update_state(string $cliVersion, ?string $state, ?string $version, ?string $expected): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-update@example.com');
        $project = $this->project($em, $owner, 'Update');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: $cliVersion);
        $bridge->updateState = null === $state ? null : CliUpdateState::from($state);
        $bridge->updateVersion = $version;
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $chips = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-update]')->each(static fn ($chip): string => trim($chip->text()));
        self::assertSame(null === $expected ? [] : [$expected], $chips);
    }

    #[TestWith([null, 'curl -fsSL http://localhost/install.sh | sh'])]
    #[TestWith([CliInstallMethod::Homebrew, 'brew upgrade loupe'])]
    public function test_an_available_update_shows_the_command_that_installs_it(?CliInstallMethod $method, string $expected): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-available@example.com');
        $project = $this->project($em, $owner, 'Available');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '2.2.0');
        $bridge->updateState = CliUpdateState::Off;
        $bridge->updateVersion = '2.3.0';
        $bridge->installMethod = $method;
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $commands = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-update-command]')->each(static fn ($node): string => trim($node->text()));
        self::assertSame([$expected], $commands);
    }

    public function test_the_update_command_starts_collapsed_behind_the_chip(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-collapsed@example.com');
        $project = $this->project($em, $owner, 'Collapsed');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '2.2.0');
        $bridge->updateState = CliUpdateState::Off;
        $bridge->updateVersion = '2.3.0';
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"]');
        $toggle = $card->filter('button[data-agent-update][data-action="disclosure#toggle"]');
        self::assertCount(1, $toggle);
        $panel = $card->filter('[id="'.$toggle->attr('aria-controls').'"]');
        self::assertCount(1, $panel->filter('[data-agent-update-command]'));
        self::assertStringNotContainsString(' open', ' '.$panel->attr('class'));
        self::assertSame('content', $panel->attr('data-disclosure-target'));
    }

    public function test_no_command_shows_without_an_available_update(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-no-command@example.com');
        $project = $this->project($em, $owner, 'No command');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '2.2.0');
        $bridge->updateState = CliUpdateState::Current;
        $bridge->installMethod = CliInstallMethod::Homebrew;
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"]');
        self::assertCount(1, $card->filter('[data-agent-update]'));
        self::assertCount(0, $card->filter('[data-agent-update-command]'));
    }

    public function test_a_semver_version_is_shown_whole(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-semver@example.com');
        $project = $this->project($em, $owner, 'Semver');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '1.10.3');
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1.10.3', $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"]')->text());
    }

    public function test_a_connection_shows_the_use_of_each_worker_pool(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-pools@example.com');
        $project = $this->project($em, $owner, 'Pools');
        // A later heartbeat carried no pools, so the counts date from the report, not from the last heartbeat.
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], lastSeenAt: new \DateTimeImmutable('2026-09-14 16:09:00'), workerPools: [
            ['name' => 'default', 'size' => 3, 'inUse' => 2, 'queued' => 0],
            ['name' => 'quick', 'size' => 1, 'inUse' => 1, 'queued' => 4],
        ], workerPoolsReportedAt: new \DateTimeImmutable('2026-09-14 16:05:00'));
        $older = $this->seedBridge($em, $owner, projects: [(string) $project->id]);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $pools = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-worker-pools]');
        self::assertStringContainsString('Worker pools', $pools->text());
        self::assertStringContainsString('As of 14 Sep 2026, 16:05', $pools->text());
        self::assertStringNotContainsString('16:09', $pools->text());
        self::assertSame(
            ['default 2 in use of 3 · 0 queued', 'quick 1 in use of 1 · 4 queued'],
            $pools->filter('[data-agent-worker-pool]')->each(static fn ($row): string => preg_replace('/\s+/', ' ', trim($row->text())) ?? ''),
        );
        // The guard: the older bridge's card renders, so the absent block is not an absent card.
        self::assertCount(1, $crawler->filter('[data-agent-connection-id="'.$older->id.'"] [data-agent-health]'));
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$older->id.'"] [data-agent-worker-pools]'));
    }

    public function test_an_empty_pool_report_shows_no_block(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-pools-empty@example.com');
        $project = $this->project($em, $owner, 'No pools');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], workerPools: []);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-health]'));
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-worker-pools]'));
    }

    public function test_an_account_that_fails_only_for_this_project_does_not_read_ready(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-project-failure@example.com');
        $project = $this->project($em, $owner, 'Project failure');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null, 'failedProjects' => [
                ['projectId' => (string) $project->id, 'reason' => 'no repository access'],
                ['projectId' => '01a1a216-0000-7000-8000-000000000001', 'reason' => 'elsewhere'],
            ]],
        ], accountsReportedAt: new \DateTimeImmutable('2026-09-14 16:05:00'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $account = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-account="work"]');
        self::assertSame('work claude-code Failing for this project', preg_replace('/\s+/', ' ', trim($account->filter('.lp-agent-card__account-line')->text())));
        self::assertStringContainsString('lp-agent-card__account--failing', (string) $account->attr('class'));
        self::assertStringNotContainsString('not affected', $account->text());
        self::assertSame('It also fails for one project that you cannot see here.', trim($account->filter('[data-agent-account-other-projects]')->text()));
    }

    public function test_a_connection_says_the_bridge_checks_a_timed_out_project_check_again(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-project-timeout@example.com');
        $project = $this->project($em, $owner, 'Project timeout');
        $failed = static fn (string $reason, bool $temporary): array => ['projectId' => (string) $project->id, 'reason' => $reason] + ($temporary ? ['temporary' => true] : []);
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'slow', 'harness' => 'codex', 'state' => 'ready', 'reason' => null, 'failedProjects' => [$failed('codex plugins could not be read', true)]],
            ['name' => 'broken', 'harness' => 'codex', 'state' => 'ready', 'reason' => null, 'failedProjects' => [$failed('no repository access', false)]],
        ], accountsReportedAt: new \DateTimeImmutable('2026-09-14 16:05:00'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"]');
        $slow = $card->filter('[data-agent-account="slow"]');
        self::assertSame(
            'The check of this account for this project timed out: codex plugins could not be read. The work of this project waits on it. The bridge checks it again within 5 minutes.',
            trim($slow->filter('[data-agent-account-project-timed-out]')->text()),
        );
        self::assertCount(0, $slow->filter('[data-agent-account-project-failure]'));
        $broken = $card->filter('[data-agent-account="broken"]');
        self::assertSame('This account fails for this project: no repository access. The work of this project waits on it.', trim($broken->filter('[data-agent-account-project-failure]')->text()));
        self::assertCount(0, $broken->filter('[data-agent-account-project-timed-out]'));
    }

    public function test_a_connection_shows_each_account_and_marks_a_failing_one(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-accounts@example.com');
        $project = $this->project($em, $owner, 'Accounts');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], lastSeenAt: new \DateTimeImmutable('2026-09-14 16:09:00'), accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
            ['name' => 'personal', 'harness' => 'claude-code', 'state' => 'failing', 'reason' => 'claude is not logged in'],
        ], accountsReportedAt: new \DateTimeImmutable('2026-09-14 16:05:00'));
        $older = $this->seedBridge($em, $owner, projects: [(string) $project->id]);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $accounts = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-accounts]');
        self::assertStringContainsString('Accounts', $accounts->text());
        self::assertStringContainsString('As of 14 Sep 2026, 16:05', $accounts->text());
        self::assertStringNotContainsString('16:09', $accounts->text());
        $ready = $accounts->filter('[data-agent-account="work"]');
        self::assertSame('ready', $ready->attr('data-agent-account-state'));
        self::assertSame('work claude-code Ready', preg_replace('/\s+/', ' ', trim($ready->filter('.lp-agent-card__account-line')->text())));
        $failing = $accounts->filter('[data-agent-account="personal"]');
        self::assertSame('failing', $failing->attr('data-agent-account-state'));
        self::assertStringContainsString('Failing', $failing->text());
        self::assertStringContainsString('claude is not logged in', $failing->filter('[data-agent-account-reason]')->text());
        self::assertStringContainsString('until it passes its check', $failing->text());
        self::assertCount(0, $ready->filter('[data-agent-account-reason]'));
        // The guard: the older bridge's card renders, so the absent block is not an absent card.
        self::assertCount(1, $crawler->filter('[data-agent-connection-id="'.$older->id.'"] [data-agent-health]'));
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$older->id.'"] [data-agent-accounts]'));
    }

    public function test_an_account_shows_a_bar_for_the_session_and_the_week_with_the_age_of_each_reading(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-usage-bars@example.com');
        $project = $this->project($em, $owner, 'Usage bars');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $future = new \DateTimeImmutable('+2 days')->format('Y-m-d H:i:s');
        $this->seedAccountReading($em, $bridge, '-2 hours', window: 'week', usedPercent: 62.0, resetsAt: $future);
        $this->seedAccountReading($em, $bridge, '-5 minutes', window: 'session', usedPercent: 97.0, resetsAt: $future);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $bars = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-usage]');
        self::assertSame(['session', 'week'], $bars->each(static fn (Crawler $bar): ?string => $bar->attr('data-agent-usage')));
        $session = $bars->eq(0);
        self::assertSame('at-stop', $session->attr('data-agent-usage-state'));
        self::assertSame('Session', trim($session->filter('.lp-usage-bar__name')->text()));
        self::assertSame('97 %, at its stop value', trim($session->filter('[data-agent-usage-value]')->text()));
        self::assertSame('97 %, at its stop value', $session->filter('progress')->attr('aria-valuetext'));
        self::assertSame('97', $session->filter('progress')->attr('value'));
        self::assertStringContainsString('Read 5m ago', $session->filter('[data-agent-usage-age]')->text());
        $week = $bars->eq(1);
        self::assertSame('open', $week->attr('data-agent-usage-state'));
        self::assertSame('62 %', trim($week->filter('[data-agent-usage-value]')->text()));
        self::assertStringContainsString('Read 2h ago', $week->filter('[data-agent-usage-age]')->text());
        self::assertCount(1, $week->filter('[data-agent-usage-reset]'));
    }

    public function test_a_bar_past_its_limit_fills_to_the_end_and_shows_the_real_value(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-usage-over@example.com');
        $project = $this->project($em, $owner, 'Usage over');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $this->seedAccountReading($em, $bridge, '-1 minute', usedPercent: 104.0, resetsAt: new \DateTimeImmutable('+1 hour')->format('Y-m-d H:i:s'), limited: true);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        $bar = $crawler->filter('[data-agent-usage="session"]');
        self::assertSame('at-limit', $bar->attr('data-agent-usage-state'));
        self::assertSame('104 %, at its limit', trim($bar->filter('[data-agent-usage-value]')->text()));
        self::assertSame('100', $bar->filter('progress')->attr('value'));
    }

    public function test_a_reading_with_no_use_value_shows_an_empty_bar_and_says_why(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-usage-null@example.com');
        $project = $this->project($em, $owner, 'Usage null');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $future = new \DateTimeImmutable('+1 hour')->format('Y-m-d H:i:s');
        $this->seedAccountReading($em, $bridge, '-1 minute', window: 'session', usedPercent: null, resetsAt: $future, limited: true);
        $this->seedAccountReading($em, $bridge, '-1 minute', window: 'week', usedPercent: null, resetsAt: $future);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        $limited = $crawler->filter('[data-agent-usage="session"]');
        self::assertSame('At its limit', trim($limited->filter('[data-agent-usage-value]')->text()));
        self::assertSame('0', $limited->filter('progress')->attr('value'));
        self::assertSame('at-limit', $limited->attr('data-agent-usage-state'));
        self::assertStringContainsString('lp-usage-bar--limit', (string) $limited->attr('class'));
        $silent = $crawler->filter('[data-agent-usage="week"]');
        self::assertSame('Use not reported', trim($silent->filter('[data-agent-usage-value]')->text()));
        self::assertSame('0', $silent->filter('progress')->attr('value'));
        self::assertSame('open', $silent->attr('data-agent-usage-state'));
    }

    public function test_a_window_past_its_reset_is_unknown_with_an_empty_bar_and_still_tells_the_age(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-usage-unknown@example.com');
        $project = $this->project($em, $owner, 'Usage unknown');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $this->seedAccountReading($em, $bridge, '-3 hours', usedPercent: 99.0, resetsAt: new \DateTimeImmutable('-1 hour')->format('Y-m-d H:i:s'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        $bar = $crawler->filter('[data-agent-usage="session"]');
        self::assertSame('unknown', $bar->attr('data-agent-usage-state'));
        self::assertSame('Unknown', trim($bar->filter('[data-agent-usage-value]')->text()));
        self::assertSame('0', $bar->filter('progress')->attr('value'));
        self::assertCount(0, $bar->filter('[data-agent-usage-reset]'));
        self::assertStringContainsString('Read 3h ago', $bar->filter('[data-agent-usage-age]')->text());
        self::assertSame('work Unknown', trim($crawler->filter('details[data-agent-accounts] [data-agent-section-summary]')->text()));
    }

    public function test_the_age_of_a_reading_counts_from_the_last_report_of_the_same_values(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-usage-seen@example.com');
        $project = $this->project($em, $owner, 'Usage seen');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $reading = $this->seedAccountReading($em, $bridge, '-3 hours', resetsAt: new \DateTimeImmutable('+1 hour')->format('Y-m-d H:i:s'));
        $reading->seenAt = new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC'));
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertStringContainsString('Read 1m ago', $crawler->filter('[data-agent-usage="session"] [data-agent-usage-age]')->text());
    }

    public function test_an_account_with_no_reading_yet_shows_an_unknown_session_and_week_bar(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-usage-none@example.com');
        $project = $this->project($em, $owner, 'Usage none');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'fresh', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
            ['name' => 'half', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $this->seedAccountReading($em, $bridge, '-1 minute', account: 'half', window: 'week', usedPercent: 40.0, resetsAt: new \DateTimeImmutable('+1 day')->format('Y-m-d H:i:s'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $bars = $crawler->filter('[data-agent-account="fresh"] [data-agent-usage]');
        self::assertSame(['session', 'week'], $bars->each(static fn (Crawler $bar): ?string => $bar->attr('data-agent-usage')));
        self::assertSame(['unknown', 'unknown'], $bars->each(static fn (Crawler $bar): ?string => $bar->attr('data-agent-usage-state')));
        self::assertSame(['Unknown', 'Unknown'], $bars->each(static fn (Crawler $bar): string => trim($bar->filter('[data-agent-usage-value]')->text())));
        self::assertSame('0', $bars->eq(0)->filter('progress')->attr('value'));
        self::assertCount(0, $bars->filter('[data-agent-usage-age]'));
        $half = $crawler->filter('[data-agent-account="half"] [data-agent-usage]');
        self::assertSame(['session', 'week'], $half->each(static fn (Crawler $bar): ?string => $bar->attr('data-agent-usage')));
        self::assertSame(['unknown', 'open'], $half->each(static fn (Crawler $bar): ?string => $bar->attr('data-agent-usage-state')));
    }

    public function test_each_section_keeps_its_choice_under_its_own_stimulus_key(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-section-keys@example.com');
        $project = $this->project($em, $owner, 'Section keys');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], workerPools: [
            ['name' => 'default', 'size' => 1, 'inUse' => 0, 'queued' => 0],
        ], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        $keys = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-controller="details-memory"]')
            ->each(static fn (Crawler $section): ?string => $section->attr('data-details-memory-key-value'));
        self::assertSame(['pools-'.$bridge->id, 'accounts-'.$bridge->id], $keys);
    }

    public function test_the_pools_and_accounts_sections_open_only_when_they_hold_a_problem(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-sections@example.com');
        $project = $this->project($em, $owner, 'Sections');
        $calm = $this->seedBridge($em, $owner, projects: [(string) $project->id], workerPools: [
            ['name' => 'default', 'size' => 2, 'inUse' => 1, 'queued' => 0],
        ], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $this->seedAccountReading($em, $calm, '-1 minute', usedPercent: 10.0, resetsAt: new \DateTimeImmutable('+1 hour')->format('Y-m-d H:i:s'));
        $this->seedAccountReading($em, $calm, '-1 minute', window: 'week', usedPercent: 20.0, resetsAt: new \DateTimeImmutable('+1 day')->format('Y-m-d H:i:s'));
        $busy = $this->seedBridge($em, $owner, projects: [(string) $project->id], workerPools: [
            ['name' => 'default', 'size' => 2, 'inUse' => 2, 'queued' => 3],
        ], accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $this->seedAccountReading($em, $busy, '-1 minute', usedPercent: 99.0, resetsAt: new \DateTimeImmutable('+1 hour')->format('Y-m-d H:i:s'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        $section = static fn (Bridge $bridge, string $name): Crawler => $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] details[data-agent-'.$name.']');
        self::assertCount(1, $section($calm, 'worker-pools'));
        self::assertNull($section($calm, 'worker-pools')->attr('open'));
        self::assertNull($section($calm, 'accounts')->attr('open'));
        self::assertNotNull($section($busy, 'worker-pools')->attr('open'));
        self::assertNotNull($section($busy, 'accounts')->attr('open'));
        self::assertSame('1 of 2 in use · 0 queued', trim($section($calm, 'worker-pools')->filter('[data-agent-section-summary]')->text()));
        self::assertSame('2 of 2 in use · 3 queued', trim($section($busy, 'worker-pools')->filter('[data-agent-section-summary]')->text()));
        self::assertSame('work ok', trim($section($calm, 'accounts')->filter('[data-agent-section-summary]')->text()));
        self::assertSame('work near its limit', trim($section($busy, 'accounts')->filter('[data-agent-section-summary]')->text()));
    }

    public function test_the_accounts_summary_names_an_unknown_window_after_a_blocked_one(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-summary-unknown@example.com');
        $project = $this->project($em, $owner, 'Summary unknown');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'codex', 'harness' => 'codex', 'state' => 'ready', 'reason' => null],
            ['name' => 'claude', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $this->seedAccountReading($em, $bridge, '-3 hours', account: 'codex', usedPercent: 50.0, resetsAt: new \DateTimeImmutable('-1 hour')->format('Y-m-d H:i:s'));
        $this->seedAccountReading($em, $bridge, '-1 minute', account: 'codex', window: 'week', usedPercent: 30.0, resetsAt: new \DateTimeImmutable('+1 day')->format('Y-m-d H:i:s'));
        $this->seedAccountReading($em, $bridge, '-1 minute', account: 'claude', window: 'week', usedPercent: 99.0, resetsAt: new \DateTimeImmutable('+1 day')->format('Y-m-d H:i:s'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        $summary = $crawler->filter('details[data-agent-accounts] [data-agent-section-summary]');
        self::assertSame('codex Unknown · claude near its limit', trim($summary->text()));
    }

    public function test_an_unused_account_is_labelled_and_its_failing_hint_says_nothing_is_off(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-accounts-unused@example.com');
        $project = $this->project($em, $owner, 'Unused accounts');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: [
            ['name' => 'spare', 'harness' => 'codex', 'state' => 'ready', 'reason' => null, 'used' => false],
            ['name' => 'idle', 'harness' => 'codex', 'state' => 'failing', 'reason' => 'no loupe server', 'used' => false],
            ['name' => 'busy', 'harness' => 'codex', 'state' => 'failing', 'reason' => 'no loupe server', 'used' => true],
            ['name' => 'old', 'harness' => 'codex', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable('2026-09-14 16:05:00'));
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $accounts = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-accounts]');
        self::assertCount(4, $accounts->filter('[data-agent-account]'));
        $spare = $accounts->filter('[data-agent-account="spare"]');
        self::assertSame('spare codex Ready Unused', preg_replace('/\s+/', ' ', trim($spare->filter('.lp-agent-card__account-line')->text())));
        $idle = $accounts->filter('[data-agent-account="idle"]');
        self::assertSame('failing', $idle->attr('data-agent-account-state'));
        self::assertStringContainsString('Unused', $idle->text());
        self::assertStringContainsString('No rule uses this account, so nothing is turned off.', $idle->text());
        self::assertStringNotContainsString('stay off', $idle->text());
        $busy = $accounts->filter('[data-agent-account="busy"]');
        self::assertStringNotContainsString('Unused', $busy->text());
        self::assertStringContainsString('stay off', $busy->text());
        self::assertStringNotContainsString('Unused', $accounts->filter('[data-agent-account="old"]')->text());
    }

    public function test_an_empty_account_report_shows_no_block(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-accounts-empty@example.com');
        $project = $this->project($em, $owner, 'No accounts');
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], accounts: []);
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-health]'));
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-accounts]'));
    }

    #[TestWith([false, true, true, 'stale', 'Stale'])]
    #[TestWith([true, true, true, 'paused', 'Paused'])]
    #[TestWith([true, true, false, 'pausing', 'Pausing'])]
    #[TestWith([true, true, null, 'pausing', 'Pausing'])]
    #[TestWith([true, false, true, 'unpausing', 'Resuming new work'])]
    #[TestWith([true, false, false, 'healthy', 'Healthy'])]
    public function test_the_health_chip_shows_the_pause_as_the_bridge_reported_it(bool $recent, bool $pauseRequested, ?bool $pausedReported, string $state, string $label): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('chip', lastSeenAt: new \DateTimeImmutable($recent ? 'now' : '-1 day'));
        $bridge->pauseRequested = $pauseRequested;
        $bridge->pausedReported = $pausedReported;
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $chip = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-health]');
        self::assertSame($state, $chip->attr('data-agent-health-state'));
        self::assertSame($label, trim($chip->text()));
    }

    public function test_a_paused_bridge_shows_when_and_by_whom(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('paused-block');
        $bridge->pauseRequested = true;
        $bridge->pauseRequestedAt = new \DateTimeImmutable('2026-09-14 16:05:00');
        $bridge->pauseRequestedBy = $owner;
        $bridge->pausedReported = true;
        $other = $this->seedBridge($this->em(), $owner, projects: [(string) $project->id]);
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $block = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-paused]');
        self::assertSame('Paused 14 Sep 2026, 16:05 by Riley Chen', preg_replace('/\s+/', ' ', trim($block->text())));
        // The guard: the other card renders, so the absent block is not an absent card.
        self::assertCount(1, $crawler->filter('[data-agent-connection-id="'.$other->id.'"] [data-agent-health]'));
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$other->id.'"] [data-agent-paused]'));
    }

    public function test_a_named_bridge_shows_its_name_and_an_unnamed_one_the_tail_of_its_id(): void
    {
        $client = static::createClient();
        [$owner, $project, $named] = $this->pauseScenario('named');
        $named->name = 'laptop';
        $unnamed = $this->seedBridge($this->em(), $owner, projects: [(string) $project->id]);
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $namedLabel = $crawler->filter('[data-agent-connection-id="'.$named->id.'"] [data-bridge-label]');
        self::assertSame('laptop', $namedLabel->text());
        self::assertSame((string) $named->id, $namedLabel->attr('title'));
        $unnamedLabel = $crawler->filter('[data-agent-connection-id="'.$unnamed->id.'"] [data-bridge-label]');
        self::assertSame(substr((string) $unnamed->id, -12), $unnamedLabel->text());
        self::assertSame((string) $unnamed->id, $unnamedLabel->attr('title'));
        self::assertCount(0, $crawler->filter('[data-agent-name-clash]'));
    }

    public function test_a_bridge_whose_name_another_bridge_holds_shows_the_clash(): void
    {
        $client = static::createClient();
        [$owner, $project, $holder] = $this->pauseScenario('clash');
        $holder->name = 'laptop';
        $holder->requestedName = 'laptop';
        $claimer = $this->seedBridge($this->em(), $owner, projects: [(string) $project->id]);
        $claimer->requestedName = 'laptop';
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-agent-connection-id="'.$claimer->id.'"]');
        self::assertSame(substr((string) $claimer->id, -12), $card->filter('[data-bridge-label]')->text());
        $warning = preg_replace('/\s+/', ' ', trim($card->filter('[data-agent-name-clash]')->text()));
        self::assertSame('Name already in use laptop Another bridge already holds this name. This bridge shows its id until the name is free, or until you change it in its rules.yaml.', $warning);
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$holder->id.'"] [data-agent-name-clash]'));
    }

    public function test_a_pause_the_bridge_has_not_confirmed_reads_as_requested(): void
    {
        $client = static::createClient();
        [$owner, $project] = $this->pauseScenario('paused-nobody', pauseRequested: true);
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertSame('Pause requested 14 Sep 2026, 16:05', preg_replace('/\s+/', ' ', trim($crawler->filter('[data-agent-paused]')->text())));
    }

    #[TestWith([false, 'pause', 'Pause new work'])]
    #[TestWith([true, 'unpause', 'Resume new work'])]
    public function test_the_owner_gets_the_pause_control_in_the_card_menu(bool $pauseRequested, string $action, string $label): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('menu-'.$action, pauseRequested: $pauseRequested);
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $menu = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] .lp-agent-card__heading [data-agent-menu][data-controller="popover"]');
        self::assertSame('Bridge actions', $menu->filter('button[data-popover-target="trigger"]')->attr('aria-label'));
        $form = $menu->filter('form[data-agent-pause-control="'.$action.'"]');
        self::assertSame('/projects/'.$project->id.'/agents/'.$bridge->id.'/'.$action, $form->attr('action'));
        self::assertSame('post', $form->attr('method'));
        self::assertSame('_top', $form->attr('data-turbo-frame'));
        self::assertCount(1, $form->filter('input[name="_csrf_token"]'));
        $button = $form->filter('button[type="submit"]');
        self::assertSame($label, trim($button->text()));
        self::assertNull($button->attr('disabled'));
    }

    public function test_a_bridge_that_takes_no_commands_shows_why_it_cannot_pause(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('outdated', capabilities: null);
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $menu = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-menu]');
        self::assertCount(0, $menu->filter('form'));
        $item = $menu->filter('button[data-agent-pause-control="pause"]');
        self::assertNotNull($item->attr('disabled'));
        self::assertSame('Update the bridge to 1.5.0 or later to pause it.', $item->attr('title'));
        self::assertSame('Update the bridge to 1.5.0 or later to pause it.', $item->filter('.sr-only')->text());
    }

    public function test_an_outdated_bridge_can_still_resume_new_work(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('outdated-unpause', capabilities: null, pauseRequested: true);
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] form[data-agent-pause-control="unpause"]');
        self::assertCount(1, $form);
        self::assertNull($form->filter('button[type="submit"]')->attr('disabled'));
    }

    public function test_the_cards_sit_in_a_frame_that_live_updates_reload(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('live');
        $topic = $this->topics()->forWorkerRuns($project->id ?? throw new \LogicException('The project has no id.'));
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $frame = $crawler->filter('turbo-frame#agents-frame[target="_top"][refresh="morph"][data-controller="live-region"]');
        self::assertCount(1, $frame);
        self::assertSame('/projects/'.$project->id.'/agents/frame', $frame->attr('data-live-region-url-value'));
        self::assertSame(['worker_run.changed'], json_decode((string) $frame->attr('data-live-region-types-value'), true));
        self::assertCount(1, $frame->filter('[data-agent-connection-id="'.$bridge->id.'"]'));
        self::assertContains($topic, self::subscribedTopics($client->getResponse()) ?? []);
        self::assertContains($topic, $crawler->filter('form#mercure-subscriptions input[data-mercure-topic]')->each(static fn (Crawler $input): ?string => $input->attr('value')));
    }

    public function test_the_live_route_answers_the_frame_alone(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->pauseScenario('fragment');
        $bridgeId = $bridge->id;
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents/frame');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#agents-frame [data-agent-connection-id="'.$bridgeId.'"]'));
        self::assertCount(0, $crawler->filter('[data-hooks-section]'));
    }

    public function test_a_stranger_cannot_read_the_live_route(): void
    {
        $client = static::createClient();
        [, $project] = $this->pauseScenario('fragment-stranger');
        $stranger = $this->user($this->em(), 'agents-fragment-stranger@example.com');
        $this->em()->clear();

        $client->loginUser($stranger);
        $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents/frame');

        self::assertResponseStatusCodeSame(403);
    }

    public function test_the_empty_state_sits_in_the_live_frame(): void
    {
        $client = static::createClient();
        $owner = $this->user($this->em(), 'agents-live-empty@example.com');
        $project = $this->project($this->em(), $owner, 'Live empty');
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#agents-frame [data-agent-empty]'));
    }

    public function test_a_refused_pause_shows_its_reason_on_the_page(): void
    {
        $client = static::createClient();
        [$owner, $project] = $this->pauseScenario('flash');
        $this->em()->clear();

        $client->loginUser($owner);
        $url = '/projects/'.$project->id.'/agents';
        $client->request(Request::METHOD_GET, $url);
        $this->addPauseFlash($client, 'This bridge is not connected to your account.');
        $crawler = $client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This bridge is not connected to your account.', $crawler->filter('[data-bridge-pause-flash]')->text());
    }

    public function test_a_member_who_cannot_manage_sees_the_reset_and_no_try_now(): void
    {
        $client = static::createClient();
        $this->denyManage();
        [$owner, $project, $bridge] = $this->tryNowScenario('member');
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $account = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-account="work"]');
        self::assertCount(0, $account->filter('[data-agent-try-now]'));
        self::assertCount(1, $account->filter('[data-agent-usage="week"] [data-agent-usage-reset]'));
    }

    public function test_a_manager_sees_try_now_as_a_post_form_with_a_token(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->tryNowScenario('manager');
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] form[data-agent-try-now="work"]');
        self::assertCount(1, $form);
        self::assertSame('/projects/'.$project->id.'/agents/'.$bridge->id.'/accounts/work/try-now', $form->attr('action'));
        self::assertSame('post', $form->attr('method'));
        self::assertCount(1, $form->filter('input[name="_csrf_token"]'));
        self::assertSame('Try now', trim($form->filter('button[type="submit"]')->text()));
        self::assertCount(1, $crawler->filter('.lp-agent-card__account-line > form[data-agent-try-now="work"]'));
        self::assertStringContainsString('lp-btn--ghost', (string) $form->filter('button')->attr('class'));
    }

    public function test_an_account_that_still_takes_work_offers_no_try_now(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->tryNowScenario('open', limited: false, usedPercent: 10.0);
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-try-now]'));
    }

    public function test_an_open_override_reads_trying_now_and_offers_no_second_press(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->tryNowScenario('trying');
        $em = $this->em();
        $em->persist(new BridgeAccountTryNow(Uuid::v7(), $bridge, 'work', new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC'))));
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $account = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-account="work"]');
        self::assertSame('Trying now', trim($account->filter('[data-agent-try-now-state="trying"]')->text()));
        self::assertCount(0, $account->filter('[data-agent-try-now]'));
    }

    public function test_a_press_that_found_the_limit_in_place_shows_when_it_was_checked_and_offers_another_try(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge, $readAt] = $this->tryNowScenario('still-limited');
        $em = $this->em();
        $override = new BridgeAccountTryNow(Uuid::v7(), $bridge, 'work', $readAt->modify('-1 minute'));
        $override->closedAt = $readAt;
        $override->checkedAt = $readAt;
        $override->stillLimited = true;
        $em->persist($override);
        $em->flush();
        $em->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        $account = $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-account="work"]');
        $checked = $readAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('H:i');
        self::assertSame('Still at its limit, checked '.$checked, trim($account->filter('[data-agent-try-now-state="still-limited"]')->text()));
        self::assertCount(1, $account->filter('form[data-agent-try-now="work"]'));
    }

    public function test_a_bridge_without_the_try_now_capability_offers_no_button(): void
    {
        $client = static::createClient();
        [$owner, $project, $bridge] = $this->tryNowScenario('outdated', capabilities: [Bridge::CAPABILITY_COMMANDS]);
        $this->em()->clear();

        $client->loginUser($owner);
        $crawler = $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-agent-connection-id="'.$bridge->id.'"] [data-agent-try-now]'));
    }

    public function test_a_try_now_refusal_shows_on_the_page(): void
    {
        $client = static::createClient();
        [$owner, $project] = $this->tryNowScenario('flash');
        $this->em()->clear();

        $client->loginUser($owner);
        $url = '/projects/'.$project->id.'/agents';
        $client->request(Request::METHOD_GET, $url);
        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $session->getFlashBag()->add('bridge-try-now', 'This account is not at its limit.');
        $session->save();
        $crawler = $client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This account is not at its limit.', $crawler->filter('[data-bridge-try-now-flash]')->text());
    }

    /**
     * An account "work" with a week reading, at its limit unless told otherwise.
     *
     * @param list<string> $capabilities
     *
     * @return array{0: User, 1: Project, 2: Bridge, 3: \DateTimeImmutable} the time the reading was read comes last
     */
    private function tryNowScenario(string $name, bool $limited = true, float $usedPercent = 100.0, array $capabilities = [Bridge::CAPABILITY_COMMANDS, Bridge::CAPABILITY_TRY_NOW]): array
    {
        $em = $this->em();
        $owner = $this->user($em, 'agents-try-now-'.$name.'@example.com');
        $project = $this->project($em, $owner, 'Agents try now '.$name);
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '1.5.0', accounts: [
            ['name' => 'work', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null],
        ], accountsReportedAt: new \DateTimeImmutable());
        $bridge->capabilities = $capabilities;
        $readAt = new \DateTimeImmutable('-10 minutes', new \DateTimeZone('UTC'));
        $this->seedAccountReading($em, $bridge, $readAt->format('Y-m-d H:i:s'), window: 'week', usedPercent: $usedPercent, resetsAt: new \DateTimeImmutable('+2 days')->format('Y-m-d H:i:s'), limited: $limited);
        $em->flush();

        return [$owner, $project, $bridge, $readAt];
    }

    public function test_a_stranger_cannot_read_connections(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = $this->user($em, 'agents-victim@example.com');
        $project = $this->project($em, $owner, 'Private crew');
        $stranger = $this->user($em, 'agents-stranger@example.com');
        $em->clear();

        $client->loginUser($stranger);
        $client->request(Request::METHOD_GET, '/projects/'.$project->id.'/agents');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string>|null $capabilities
     *
     * @return array{0: User, 1: Project, 2: Bridge}
     */
    private function pauseScenario(
        string $name,
        \DateTimeImmutable $lastSeenAt = new \DateTimeImmutable(),
        ?array $capabilities = [Bridge::CAPABILITY_COMMANDS],
        bool $pauseRequested = false,
    ): array {
        $em = $this->em();
        $owner = $this->user($em, 'agents-pause-'.$name.'@example.com');
        $project = $this->project($em, $owner, 'Agents pause '.$name);
        $bridge = $this->seedBridge($em, $owner, projects: [(string) $project->id], cliVersion: '1.5.0', lastSeenAt: $lastSeenAt);
        $bridge->capabilities = $capabilities;
        $bridge->pauseRequested = $pauseRequested;
        $bridge->pauseRequestedAt = $pauseRequested ? new \DateTimeImmutable('2026-09-14 16:05:00') : null;
        $em->flush();

        return [$owner, $project, $bridge];
    }

    /** The pause routes refuse only a bridge that goes away after the lookup, so the test writes the flash itself. */
    private function addPauseFlash(KernelBrowser $client, string $message): void
    {
        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $session->getFlashBag()->add('bridge-pause', $message);
        $session->save();
    }

    private function topics(): ProjectTopicBuilder
    {
        $topics = static::getContainer()->get(ProjectTopicBuilder::class);
        self::assertInstanceOf(ProjectTopicBuilder::class, $topics);

        return $topics;
    }
}
