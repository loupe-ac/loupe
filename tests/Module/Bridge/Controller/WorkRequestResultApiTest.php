<?php

declare(strict_types=1);

namespace App\Tests\Module\Bridge\Controller;

use App\Module\Account\Entity\User;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Project\Entity\Project;
use App\Outbox\AgentPush;
use App\Tests\Module\Bridge\BridgeScenario;
use App\Tests\Support\AgentCredential;
use App\Tests\Support\RecordingAuditor;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Uid\Uuid;

final class WorkRequestResultApiTest extends WebTestCase
{
    use BridgeScenario;

    private const string NOW = '2026-10-01T12:30:00+00:00';

    public function test_a_done_result_settles_the_claim(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-done@example.com');
        $audit = RecordingAuditor::installedIn(static::getContainer());
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'done']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['workRequestId' => (string) $request->id, 'state' => 'done'], $this->json($client));
        $stored = $this->reload($request);
        self::assertSame(WorkRequestState::Done, $stored->state);
        self::assertNull($stored->reason);
        self::assertSame(self::NOW, $stored->settledAt?->format(\DateTimeInterface::ATOM));

        $payloads = $this->outboxPayloads();
        self::assertSame(['claimed', 'done'], array_column($payloads, 'state'));
        self::assertStringNotContainsString($token, json_encode($payloads, \JSON_THROW_ON_ERROR));

        $record = $audit->record('bridge.work_request_settled');
        self::assertSame((string) $request->id, $record->subject?->id);
        self::assertSame('done', $record->context['state']);
        self::assertStringNotContainsString($token, json_encode($record->context, \JSON_THROW_ON_ERROR));
    }

    public function test_a_refused_result_keeps_its_reason_code(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-refused@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'refused', 'reason' => 'worker-busy']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('refused', $this->json($client)['state']);
        $stored = $this->reload($request);
        self::assertSame(WorkRequestState::Refused, $stored->state);
        self::assertSame('worker-busy', $stored->reason);
    }

    /** A bridge that lost the reply can send the same result again. */
    public function test_a_repeated_result_answers_the_same_and_changes_nothing(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-repeat@example.com');
        $audit = RecordingAuditor::installedIn(static::getContainer());
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);
        $body = ['claimToken' => $token, 'state' => 'done'];

        $this->put($client, $raw, $this->path($bridge, $request), $body);
        self::assertResponseStatusCodeSame(200);
        $this->clock()->sleep(60);

        $this->put($client, $raw, $this->path($bridge, $request), $body);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['workRequestId' => (string) $request->id, 'state' => 'done'], $this->json($client));
        self::assertSame(self::NOW, $this->reload($request)->settledAt?->format(\DateTimeInterface::ATOM));
        self::assertCount(2, $this->outboxPayloads());
        self::assertCount(1, $audit->records('bridge.work_request_settled'));
    }

    public function test_a_different_result_after_the_settlement_loses(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-other@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'done']);
        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'refused']);

        $this->assertRefused($client, 409, 'claim_lost');
        self::assertSame(WorkRequestState::Done, $this->reload($request)->state);
    }

    /** After a lapse and a new claim, the old holder's result must not replace the new holder's work. */
    public function test_a_stale_token_after_a_reopen_and_a_new_claim_loses(): void
    {
        [$client, $owner, $project, $first] = $this->scenario('result-stale@example.com');
        $second = $this->bridgeFor($owner, $project);
        $raw = $this->token($owner);
        [$request, $stale] = $this->claimed($client, $raw, $project, $first);

        $this->clock()->sleep(1801);
        $repository = static::getContainer()->get(WorkRequestRepository::class);
        self::assertInstanceOf(WorkRequestRepository::class, $repository);
        self::assertCount(1, $repository->reopenLapsed($this->clock()->now(), [], new \DateTimeImmutable('2000-01-01')));
        $this->post($client, $raw, '/api/v1/bridge/bridges/'.$second->id.'/work-requests/'.$request->id.'/claim');
        self::assertResponseStatusCodeSame(200);
        $fresh = $this->json($client)['claimToken'];

        $this->put($client, $raw, $this->path($first, $request), ['claimToken' => $stale, 'state' => 'done']);

        $this->assertRefused($client, 409, 'claim_lost');
        $stored = $this->reload($request);
        self::assertSame(WorkRequestState::Claimed, $stored->state);
        self::assertTrue($second->id->equals($stored->bridgeId));
        self::assertSame($fresh, $stored->claimToken?->toRfc4122());

        $this->put($client, $raw, $this->path($second, $request), ['claimToken' => $fresh, 'state' => 'done']);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_the_token_of_another_bridge_loses(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-bridge@example.com');
        $other = $this->bridgeFor($owner, $project);
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($other, $request), ['claimToken' => $token, 'state' => 'done']);

        $this->assertRefused($client, 409, 'claim_lost');
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    public function test_an_unknown_token_loses(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-token@example.com');
        $raw = $this->token($owner);
        [$request] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => (string) Uuid::v4(), 'state' => 'done']);

        $this->assertRefused($client, 409, 'claim_lost');
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    public function test_a_request_of_another_owner_is_not_found(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-owner@example.com');
        [$request, $token] = $this->claimed($client, $this->token($owner), $project, $bridge);
        $stranger = $this->user($this->em(), 'result-owner-stranger@example.com');

        $this->put($client, $this->token($stranger), $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'done']);

        $this->assertRefused($client, 404, 'work_request_not_found');
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    public function test_an_unknown_request_is_not_found(): void
    {
        [$client, $owner, , $bridge] = $this->scenario('result-unknown@example.com');

        $this->put($client, $this->token($owner), '/api/v1/bridge/bridges/'.$bridge->id.'/work-requests/'.Uuid::v7().'/result', ['claimToken' => (string) Uuid::v4(), 'state' => 'done']);

        $this->assertRefused($client, 404, 'work_request_not_found');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidBodies(): iterable
    {
        $token = '"claimToken":"0d6c7d55-5b2c-4a54-9a5b-7b1b0e7f5e21"';

        yield 'no body' => ['', 'invalid_state'];
        yield 'no state' => ['{'.$token.'}', 'invalid_state'];
        yield 'the claimed state' => ['{'.$token.',"state":"claimed"}', 'invalid_state'];
        yield 'the cancelled state' => ['{'.$token.',"state":"cancelled"}', 'invalid_state'];
        yield 'a state that is not text' => ['{'.$token.',"state":7}', 'invalid_state'];
        yield 'no claim token' => ['{"state":"done"}', 'invalid_claim_token'];
        yield 'a claim token that is not a uuid' => ['{"claimToken":"abc","state":"done"}', 'invalid_claim_token'];
        yield 'a claim token that is not text' => ['{"claimToken":7,"state":"done"}', 'invalid_claim_token'];
        yield 'a reason that is not a code' => ['{'.$token.',"state":"refused","reason":"The worker is busy."}', 'invalid_reason'];
        yield 'a reason that is not text' => ['{'.$token.',"state":"refused","reason":["x"]}', 'invalid_reason'];
        yield 'a reason that is too long' => ['{'.$token.',"state":"refused","reason":"'.str_repeat('a', WorkRequest::MAX_REASON_LENGTH + 1).'"}', 'invalid_reason'];
    }

    #[DataProvider('invalidBodies')]
    public function test_an_invalid_body_is_refused_with_a_code(string $body, string $code): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-invalid@example.com');
        $raw = $this->token($owner);
        [$request] = $this->claimed($client, $raw, $project, $bridge);

        $this->send($client, $raw, $this->path($bridge, $request), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($code, $this->json($client)['code'] ?? null);
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    public function test_a_hand_back_opens_the_request_again_and_keeps_its_match(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back@example.com');
        $raw = $this->token($owner);
        $audit = RecordingAuditor::installedIn(static::getContainer());
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);
        $session = '6d5f2c52-6e0a-4d3a-9d09-0e3b2f4c1a77';

        $this->put($client, $raw, $this->path($bridge, $request), self::handBack($token, ['sessionId' => $session]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['workRequestId' => (string) $request->id, 'state' => 'open'], $this->json($client));
        $stored = $this->reload($request);
        self::assertSame(WorkRequestState::Open, $stored->state);
        self::assertNull($stored->bridgeId);
        self::assertNull($stored->claimToken);
        self::assertNull($stored->waitUntil);
        self::assertSame(['usage-limit', 'work', $session], [$stored->waitCause, $stored->waitAccount, $stored->resumeSessionId?->toRfc4122()]);
        self::assertTrue($bridge->id->equals($stored->targetBridgeId));
        self::assertSame(1, $stored->claims);
        self::assertSame('open', $this->outboxPayloads()[1]['state']);
        self::assertSame($session, $this->outboxPayloads()[1]['resumeSessionId']);
        self::assertSame('work', $this->em()->getConnection()->fetchOne('SELECT account FROM bridge_work_matches WHERE work_request_id = ?', [(string) $request->id]));
        self::assertSame('usage-limit', $audit->record('bridge.work_request_handed_back')->context['cause']);
    }

    public function test_a_network_hand_back_opens_the_request_again_for_five_minutes_with_no_match(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back-network@example.com');
        $raw = $this->token($owner);
        $audit = RecordingAuditor::installedIn(static::getContainer());
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);
        $session = '6d5f2c52-6e0a-4d3a-9d09-0e3b2f4c1a77';
        $now = $this->clock()->now();

        $this->put($client, $raw, $this->path($bridge, $request), self::networkHandBack($token, ['sessionId' => $session]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['workRequestId' => (string) $request->id, 'state' => 'open'], $this->json($client));
        $stored = $this->reload($request);
        self::assertSame(WorkRequestState::Open, $stored->state);
        self::assertNull($stored->bridgeId);
        self::assertNull($stored->claimToken);
        self::assertSame(['network', 'work', $session], [$stored->waitCause, $stored->waitAccount, $stored->resumeSessionId?->toRfc4122()]);
        self::assertTrue($bridge->id->equals($stored->targetBridgeId));
        $waitUntil = $stored->waitUntil ?? throw new \LogicException('A network wait has a time.');
        self::assertSame($now->getTimestamp() + 300, $waitUntil->getTimestamp());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM bridge_work_matches WHERE work_request_id = ?', [(string) $request->id]));
        self::assertSame('network', $audit->record('bridge.work_request_handed_back')->context['cause']);
    }

    public function test_a_login_hand_back_opens_the_request_again_with_no_clock_and_no_match(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back-login@example.com');
        $raw = $this->token($owner);
        $audit = RecordingAuditor::installedIn(static::getContainer());
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);
        $session = '6d5f2c52-6e0a-4d3a-9d09-0e3b2f4c1a77';

        $this->put($client, $raw, $this->path($bridge, $request), self::networkHandBack($token, ['cause' => 'login-expired', 'sessionId' => $session]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['workRequestId' => (string) $request->id, 'state' => 'open'], $this->json($client));
        $stored = $this->reload($request);
        self::assertSame(WorkRequestState::Open, $stored->state);
        self::assertSame(['login-expired', 'work', $session], [$stored->waitCause, $stored->waitAccount, $stored->resumeSessionId?->toRfc4122()]);
        self::assertNull($stored->waitUntil);
        self::assertTrue($bridge->id->equals($stored->targetBridgeId));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM bridge_work_matches WHERE work_request_id = ?', [(string) $request->id]));
        self::assertSame('login-expired', $audit->record('bridge.work_request_handed_back')->context['cause']);
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidNetworkHandBacks')]
    public function test_an_invalid_login_hand_back_is_refused_with_a_code(array $changes, string $code): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back-login-invalid@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), self::networkHandBack($token, ['cause' => 'login-expired', ...$changes]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame($code, $this->json($client)['code'] ?? null);
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidNetworkHandBacks(): iterable
    {
        yield 'no account' => [['account' => null], 'invalid_hand_back'];
        yield 'a malformed account' => [['account' => 'Not An Account'], 'invalid_hand_back'];
        yield 'a session that is not a uuid' => [['sessionId' => 'abc'], 'invalid_hand_back'];
        yield 'no turn flag' => [['hasAssistantTurn' => null], 'invalid_hand_back'];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidNetworkHandBacks')]
    public function test_an_invalid_network_hand_back_is_refused_with_a_code(array $changes, string $code): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back-network-invalid@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), self::networkHandBack($token, $changes));

        self::assertResponseStatusCodeSame(422);
        self::assertSame($code, $this->json($client)['code'] ?? null);
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidHandBacks(): iterable
    {
        yield 'no cause' => [['cause' => null], 'invalid_cause'];
        yield 'another cause' => [['cause' => 'storm'], 'invalid_cause'];
        yield 'no account' => [['account' => null], 'invalid_hand_back'];
        yield 'a malformed account' => [['account' => 'Not An Account'], 'invalid_hand_back'];
        yield 'no reading' => [['reading' => null], 'invalid_hand_back'];
        yield 'a reading with a malformed window' => [['reading' => ['window' => 'A week', 'usedPercent' => 100, 'resetsAt' => '2026-10-04T17:00:00Z', 'limited' => true, 'source' => 'stream']], 'invalid_hand_back'];
        yield 'a reading with a use above 200' => [['reading' => ['window' => 'week', 'usedPercent' => 201, 'resetsAt' => '2026-10-04T17:00:00Z', 'limited' => true, 'source' => 'stream']], 'invalid_hand_back'];
        yield 'a reading with a relative reset' => [['reading' => ['window' => 'week', 'usedPercent' => 100, 'resetsAt' => 'tomorrow', 'limited' => true, 'source' => 'stream']], 'invalid_hand_back'];
        yield 'a reading that resets in a year' => [['reading' => ['window' => 'week', 'usedPercent' => 100, 'resetsAt' => '2027-10-04T17:00:00Z', 'limited' => true, 'source' => 'stream']], 'invalid_hand_back'];
        yield 'a reading with no limited flag' => [['reading' => ['window' => 'week', 'usedPercent' => 100, 'resetsAt' => '2026-10-04T17:00:00Z', 'source' => 'stream']], 'invalid_hand_back'];
        yield 'a session that is not a uuid' => [['sessionId' => 'abc'], 'invalid_hand_back'];
        yield 'no turn flag' => [['hasAssistantTurn' => null], 'invalid_hand_back'];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidHandBacks')]
    public function test_an_invalid_hand_back_is_refused_with_a_code(array $changes, string $code): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back-invalid@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), self::handBack($token, $changes));

        self::assertResponseStatusCodeSame(422);
        self::assertSame($code, $this->json($client)['code'] ?? null);
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    public function test_a_hand_back_with_a_stale_token_loses(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-hand-back-stale@example.com');
        $raw = $this->token($owner);
        [$request] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), self::handBack('0d6c7d55-5b2c-4a54-9a5b-7b1b0e7f5e21'));

        $this->assertRefused($client, 409, 'claim_lost');
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private static function networkHandBack(string $token, array $changes = []): array
    {
        return array_replace([
            'claimToken' => $token,
            'state' => 'open',
            'cause' => 'network',
            'account' => 'work',
            'sessionId' => null,
            'hasAssistantTurn' => true,
        ], $changes);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private static function handBack(string $token, array $changes = []): array
    {
        return array_replace([
            'claimToken' => $token,
            'state' => 'open',
            'cause' => 'usage-limit',
            'account' => 'work',
            'reading' => ['window' => 'week', 'usedPercent' => 100, 'resetsAt' => '2026-10-04T17:00:00Z', 'limited' => true, 'source' => 'stream'],
            'sessionId' => null,
            'hasAssistantTurn' => true,
        ], $changes);
    }

    public function test_a_blank_reason_is_stored_as_none(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-blank@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'refused', 'reason' => '  ']);

        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->reload($request)->reason);
    }

    public function test_a_widget_token_is_refused_by_the_firewall(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-widget@example.com');
        [$request, $token] = $this->claimed($client, $this->token($owner), $project, $bridge);
        $raw = AgentCredential::tokenFor(static::getContainer(), $owner, 'site-review', $project);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'done']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    /** The bridge reads a 404 with no error code as a server with no result endpoint. */
    public function test_it_is_absent_with_no_error_code_while_push_is_switched_off(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-flag@example.com');
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);
        $this->em()->getConnection()->executeStatement("UPDATE feature_flag SET value = 'false' WHERE name = ?", [AgentPush::FLAG]);

        $this->put($client, $raw, $this->path($bridge, $request), ['claimToken' => $token, 'state' => 'done']);

        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('"error"', (string) $client->getResponse()->getContent());
        self::assertSame(WorkRequestState::Claimed, $this->reload($request)->state);
    }

    public function test_results_have_their_own_limit(): void
    {
        [$client, $owner, $project, $bridge] = $this->scenario('result-limit@example.com');
        static::getContainer()->set('limiter.agent_work_request_results', new RateLimiterFactory(
            ['id' => 'agent_work_request_results', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
            new InMemoryStorage(),
        ));
        $raw = $this->token($owner);
        [$request, $token] = $this->claimed($client, $raw, $project, $bridge);
        $body = ['claimToken' => $token, 'state' => 'done'];

        $this->put($client, $raw, $this->path($bridge, $request), $body);
        self::assertResponseStatusCodeSame(200);

        $this->put($client, $raw, $this->path($bridge, $request), $body);
        self::assertResponseStatusCodeSame(429);
    }

    /**
     * @param non-empty-string $email
     *
     * @return array{KernelBrowser, User, Project, Bridge}
     */
    private function scenario(string $email): array
    {
        $client = static::createClient();
        $client->disableReboot();
        static::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $owner = $this->user($em, $email);
        $project = $this->project($em, $owner, 'Result Project');

        return [$client, $owner, $project, $this->bridgeFor($owner, $project)];
    }

    /** @return array{WorkRequest, string} the request and its claim token, claimed through the endpoint */
    private function claimed(KernelBrowser $client, string $raw, Project $project, Bridge $bridge): array
    {
        $request = $this->seedWorkRequest($this->em(), $project);
        $this->post($client, $raw, '/api/v1/bridge/bridges/'.$bridge->id.'/work-requests/'.$request->id.'/claim');
        self::assertResponseStatusCodeSame(200);
        $token = $this->json($client)['claimToken'];
        self::assertIsString($token);

        return [$request, $token];
    }

    private function bridgeFor(User $owner, Project $project): Bridge
    {
        $projectId = ($project->id ?? throw new \LogicException('A flushed project has an id.'))->toRfc4122();
        $bridge = $this->seedBridge($this->em(), $owner, projects: [$projectId]);
        $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
        $bridge->accounts = [['name' => 'work', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['implement']]];
        $this->em()->flush();

        return $bridge;
    }

    private function token(User $owner): string
    {
        return AgentCredential::agentToken(static::getContainer(), $owner);
    }

    private function clock(): MockClock
    {
        $clock = static::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    private function path(Bridge $bridge, WorkRequest $request): string
    {
        return '/api/v1/bridge/bridges/'.$bridge->id.'/work-requests/'.$request->id.'/result';
    }

    private function post(KernelBrowser $client, string $raw, string $path): void
    {
        $client->request(
            Request::METHOD_POST,
            $path,
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: '{"account":"work"}',
        );
    }

    /** @param array<string, mixed> $body */
    private function put(KernelBrowser $client, string $raw, string $path, array $body): void
    {
        $this->send($client, $raw, $path, json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function send(KernelBrowser $client, string $raw, string $path, string $body): void
    {
        $client->request(
            Request::METHOD_PUT,
            $path,
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$raw,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            content: $body,
        );
    }

    private function assertRefused(KernelBrowser $client, int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame($code, $this->json($client)['code'] ?? null);
    }

    /** @return array<mixed> */
    private function json(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function reload(WorkRequest $request): WorkRequest
    {
        $em = $this->em();
        $em->clear();
        $stored = $em->find(WorkRequest::class, $request->id);
        self::assertInstanceOf(WorkRequest::class, $stored);

        return $stored;
    }

    /** @return list<array<string, mixed>> */
    private function outboxPayloads(): array
    {
        /** @var list<string> $payloads */
        $payloads = $this->em()->getConnection()->fetchFirstColumn(
            "SELECT payload FROM outbox_events WHERE type = 'bridge.work_request' ORDER BY sequence",
        );

        return array_map(static fn (string $payload): array => json_decode($payload, true, flags: \JSON_THROW_ON_ERROR), $payloads);
    }
}
