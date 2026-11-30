<?php

declare(strict_types=1);

namespace App\Tests\Module\Bridge\Command;

use App\Module\Bridge\Command\ExpireSubjectWorkRequestsCommand;
use App\Module\Bridge\Command\ExpireSubjectWorkRequestsHandler;
use App\Module\Bridge\Command\WithdrawWorkRequestCommand;
use App\Module\Bridge\Command\WithdrawWorkRequestHandler;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\UntakenSubjectWork;
use App\Module\Bridge\Service\WorkRequestAnnouncer;
use App\Module\Bridge\Service\WorkTakers;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Bridge\ValueObject\WorkSubject;
use App\Module\Bridge\WorkSubject\WorkSubjectHandlers;
use App\Module\Project\Entity\Project;
use App\Module\Workflow\Contract\PersonWork;
use App\Module\Workflow\Contract\WorkHolds;
use App\Module\Workflow\Contract\WorkLedger;
use App\Outbox\OutboxWriter;
use App\Tests\Module\Bridge\BlockingRepositories;
use App\Tests\Module\Bridge\BridgeScenario;
use App\Tests\Module\Bridge\WorkSubject\RecordingWorkSubjectHandler;
use App\Tests\Support\NoCardTitles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Ubermuda\AuditBundle\Auditor;

final class ExpireSubjectWorkRequestsHandlerTest extends KernelTestCase
{
    use BlockingRepositories;
    use BridgeScenario;

    private const string NOW = '2026-10-01 12:00:00';

    public function test_the_open_requests_of_other_subjects_past_the_timeout_expire(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-subjects@example.com'), 'Expire Subjects');
        $lapsed = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 10:00:00'), subject: $this->analysis());
        $recent = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 10:00:01'), subject: $this->analysis());
        $claimed = $this->seedWorkRequest($em, $project, state: WorkRequestState::Claimed, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis());
        $card = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'));
        $subjects = new RecordingWorkSubjectHandler();

        self::assertSame(1, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        self::assertSame(WorkRequestState::Expired, $em->find(WorkRequest::class, $lapsed->id)?->state);
        foreach ([[$recent, WorkRequestState::Open], [$claimed, WorkRequestState::Claimed], [$card, WorkRequestState::Open]] as [$request, $state]) {
            self::assertSame($state, $em->find(WorkRequest::class, $request->id)?->state);
        }
        self::assertSame([(string) $lapsed->id], array_map(static fn (WorkRequest $request): string => (string) $request->id, $subjects->expired));
        self::assertSame([(string) $lapsed->id], array_column($this->outboxPayloads(), 'workRequestId'));
    }

    public function test_an_open_request_of_a_person_on_a_card_never_expires(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-person@example.com'), 'Expire Person');
        $ruleId = PersonWork::RULE_PREFIX.'send-agent';
        $old = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-09-01 08:00:00'), ruleId: $ruleId);
        $reopened = $this->seedWorkRequest($em, $project, kind: 'tech-design', createdAt: new \DateTimeImmutable('2026-09-01 08:00:00'), ruleId: $ruleId, reopenedAt: new \DateTimeImmutable('2026-09-02 08:00:00'));
        $workflow = $this->seedWorkRequest($em, $project, kind: 'merge', createdAt: new \DateTimeImmutable('2026-09-01 08:00:00'));
        $subjects = new RecordingWorkSubjectHandler();

        self::assertSame(0, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        foreach ([$old, $reopened, $workflow] as $request) {
            self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $request->id)?->state);
        }
        self::assertSame([], $subjects->expired);
    }

    public function test_an_open_session_request_of_a_person_expires_after_two_minutes(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-session@example.com'), 'Expire Session');
        $lapsed = $this->seedWorkRequest($em, $project, kind: 'session', capability: 'session', createdAt: new \DateTimeImmutable('2026-10-01 11:57:59'), ruleId: 'inbox:start-session');
        $waiting = $this->seedWorkRequest($em, $project, cardId: Uuid::v7(), kind: 'session', capability: 'session', createdAt: new \DateTimeImmutable('2026-10-01 11:58:01'), ruleId: 'inbox:start-session');
        $claimed = $this->seedWorkRequest($em, $project, cardId: Uuid::v7(), kind: 'session', capability: 'session', state: WorkRequestState::Claimed, createdAt: new \DateTimeImmutable('2026-10-01 11:00:00'), ruleId: 'inbox:start-session');
        $otherRule = $this->seedWorkRequest($em, $project, cardId: Uuid::v7(), kind: 'session', capability: 'session', createdAt: new \DateTimeImmutable('2026-10-01 11:00:00'), ruleId: 'product-design-session');
        $otherKind = $this->seedWorkRequest($em, $project, cardId: Uuid::v7(), kind: 'send-agent', createdAt: new \DateTimeImmutable('2026-10-01 11:00:00'), ruleId: 'inbox:send-agent');

        self::assertSame(1, $this->handler(new RecordingWorkSubjectHandler())(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        foreach ([[$lapsed, WorkRequestState::Expired], [$waiting, WorkRequestState::Open], [$claimed, WorkRequestState::Claimed], [$otherRule, WorkRequestState::Open], [$otherKind, WorkRequestState::Open]] as [$request, $state]) {
            self::assertSame($state, $em->find(WorkRequest::class, $request->id)?->state);
        }
        self::assertSame([(string) $lapsed->id], array_column($this->outboxPayloads(), 'workRequestId'));
    }

    /** No event reaches these requests, so only the sweep can find that no bridge can take one. */
    public function test_a_request_that_fails_with_no_taker_expires_long_before_the_timeout(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-untaken@example.com'), 'Expire Untaken');
        $recent = new \DateTimeImmutable('2026-10-01 11:59:00');
        $flagged = $this->seedWorkRequest($em, $project, createdAt: $recent, subject: $this->analysis(), failWhenNoTaker: true);
        $unflagged = $this->seedWorkRequest($em, $project, createdAt: $recent, subject: $this->analysis());
        $card = $this->seedWorkRequest($em, $project, createdAt: $recent, failWhenNoTaker: true);
        $subjects = new RecordingWorkSubjectHandler();

        self::assertSame(1, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        self::assertSame([(string) $flagged->id], array_map(static fn (WorkRequest $request): string => (string) $request->id, $subjects->expired));
        $em->clear();
        $expired = $em->find(WorkRequest::class, $flagged->id);
        self::assertSame([WorkRequestState::Expired, WorkRequest::REASON_NO_TAKER], [$expired?->state, $expired?->reason]);
        foreach ([$unflagged, $card] as $request) {
            self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $request->id)?->state);
        }
    }

    /** The bridge could run the work, then went quiet with no event. */
    public function test_a_request_expires_when_its_only_capable_bridge_is_quiet(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-quiet@example.com'), 'Expire Quiet');
        $bridge = $this->seedBridge($em, $project->owner, projects: [(string) $project->id], lastSeenAt: new \DateTimeImmutable('2026-10-01 11:00:00'));
        $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
        $bridge->workKinds = ['analysis:implement'];
        $em->flush();
        $request = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 11:59:00'), subject: $this->analysis(), failWhenNoTaker: true);

        self::assertSame(1, $this->handler(new RecordingWorkSubjectHandler())(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        $expired = $em->find(WorkRequest::class, $request->id);
        self::assertSame([WorkRequestState::Expired, WorkRequest::REASON_NO_TAKER], [$expired?->state, $expired?->reason]);
    }

    /** The reason says why the work failed, so the check for a taker runs before the timeout. */
    public function test_a_request_past_the_timeout_that_fails_with_no_taker_keeps_the_reason_and_counts_once(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-untaken-old@example.com'), 'Expire Untaken Old');
        $flagged = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis(), failWhenNoTaker: true);
        $subjects = new RecordingWorkSubjectHandler();

        self::assertSame(1, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        self::assertCount(1, $subjects->expired);
        $em->clear();
        self::assertSame(WorkRequest::REASON_NO_TAKER, $em->find(WorkRequest::class, $flagged->id)?->reason);
    }

    public function test_a_tick_with_nothing_to_expire_answers_zero(): void
    {
        self::bootKernel();

        self::assertSame(0, $this->handler(new RecordingWorkSubjectHandler())(new ExpireSubjectWorkRequestsCommand()));
    }

    /** A bridge can claim the request between the read and the expiry. Its claim stands. */
    public function test_an_expiry_only_if_open_leaves_a_claimed_request(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-claimed@example.com'), 'Expire Claimed');
        $claimed = $this->seedWorkRequest($em, $project, state: WorkRequestState::Claimed, subject: $this->analysis());
        $subjects = new RecordingWorkSubjectHandler();

        self::assertFalse($this->withdraw($subjects)(new WithdrawWorkRequestCommand($claimed->id ?? throw new \LogicException(), WorkRequestState::Expired, onlyIfOpen: true)));

        $em->clear();
        self::assertSame(WorkRequestState::Claimed, $em->find(WorkRequest::class, $claimed->id)?->state);
        self::assertSame([], $subjects->expired);
    }

    /** The end of the hold restarts the timeout of each request it marked, so the sweep must not expire one first. */
    public function test_a_sweep_during_a_work_hold_expires_no_request_of_the_project(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-held@example.com'), 'Expire Held');
        $this->repositoryWithGaps($project);
        $old = new \DateTimeImmutable('2026-10-01 08:00:00');
        $marked = $this->seedWorkRequest($em, $project, createdAt: $old, subject: $this->analysis());
        $marked->workHoldSince = $old;
        $session = $this->seedWorkRequest($em, $project, kind: 'session', capability: 'session', createdAt: $old, ruleId: 'inbox:start-session');
        $session->workHoldSince = $old;
        $person = $this->seedWorkRequest($em, $project, createdAt: $old, ruleId: PersonWork::RULE_PREFIX.'send-agent');
        $person->workHoldSince = $old;
        $em->flush();
        // The hold committed, and its listener has not marked this one yet.
        $unmarked = $this->seedWorkRequest($em, $project, createdAt: $old, subject: $this->analysis());
        $subjects = new RecordingWorkSubjectHandler();

        self::assertSame(0, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        foreach ([$marked, $session, $person, $unmarked] as $request) {
            self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $request->id)?->state);
        }
        self::assertSame([], $subjects->expired);
    }

    /** The sweep reads a request, then the end of a hold restarts its timeout before the expiry locks it. */
    public function test_an_expiry_by_deadline_leaves_a_request_whose_timeout_restarted(): void
    {
        self::bootKernel();
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-restarted@example.com'), 'Expire Restarted');
        $restarted = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis(), reopenedAt: new \DateTimeImmutable(self::NOW));
        $subjects = new RecordingWorkSubjectHandler();

        self::assertFalse($this->withdraw($subjects)(new WithdrawWorkRequestCommand($restarted->id ?? throw new \LogicException(), WorkRequestState::Expired, onlyIfOpen: true, deadline: new \DateTimeImmutable('2026-10-01 10:00:00'))));

        $em->clear();
        self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $restarted->id)?->state);
        self::assertSame([], $subjects->expired);
    }

    /** The account takes work again when a person logs in, so no timeout may drop the work that waits for it. */
    public function test_a_request_that_waits_for_an_expired_login_never_times_out(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-login@example.com'), 'Expire Login');
        $this->loginBridge($em, $project, Bridge::ACCOUNT_CAUSE_LOGIN);
        $request = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis());
        $flagged = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis(), failWhenNoTaker: true);
        $subjects = new RecordingWorkSubjectHandler();

        self::assertSame(0, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        foreach ([$request, $flagged] as $waiting) {
            self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $waiting->id)?->state);
        }
        self::assertSame([], $subjects->expired);
    }

    public function test_a_request_of_an_account_that_fails_for_another_cause_times_out(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-other-cause@example.com'), 'Expire Other Cause');
        $this->loginBridge($em, $project, null);
        $request = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis());

        self::assertSame(1, $this->handler(new RecordingWorkSubjectHandler())(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        self::assertSame(WorkRequestState::Expired, $em->find(WorkRequest::class, $request->id)?->state);
    }

    /** The bridge needs time to claim the work after the login works, so the wait restarts while the login is gone. */
    public function test_a_request_that_waited_for_a_login_gets_a_whole_timeout_after_the_login_works(): void
    {
        self::bootKernel();
        $clock = new MockClock(self::NOW);
        self::getContainer()->set('clock', $clock);
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-recovered@example.com'), 'Expire Recovered');
        $bridge = $this->loginBridge($em, $project, Bridge::ACCOUNT_CAUSE_LOGIN);
        $request = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis());
        $subjects = new RecordingWorkSubjectHandler();
        self::assertSame(0, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        self::assertEquals(new \DateTimeImmutable(self::NOW), $em->find(WorkRequest::class, $request->id)?->reopenedAt);
        $bridge = $em->find(Bridge::class, ['owner' => $bridge->owner->id, 'id' => $bridge->id]) ?? throw new \LogicException('The bridge is stored.');
        $bridge->accounts = [['name' => 'claude', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['analysis:implement']]];
        $bridge->workKinds = ['analysis:implement'];
        $em->flush();

        self::assertSame(0, $this->handler($subjects)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $request->id)?->state);
        self::assertSame([], $subjects->expired);
    }

    /** The login can fail between the read of the sweep and the lock of the expiry. */
    public function test_an_expiry_outside_a_login_wait_leaves_a_request_whose_login_is_gone(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-login-race@example.com'), 'Expire Login Race');
        $this->loginBridge($em, $project, Bridge::ACCOUNT_CAUSE_LOGIN);
        $request = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis());
        $subjects = new RecordingWorkSubjectHandler();

        self::assertFalse($this->withdraw($subjects)(new WithdrawWorkRequestCommand($request->id ?? throw new \LogicException(), WorkRequestState::Expired, onlyIfOpen: true, deadline: new \DateTimeImmutable('2026-10-01 10:00:00'), outsideLoginWaitOnly: true)));

        $em->clear();
        self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $request->id)?->state);
        self::assertSame([], $subjects->expired);
    }

    /** A person waits at the screen for a session, so a login wait must not open a terminal hours later. */
    public function test_a_session_request_of_a_person_expires_while_a_login_is_gone(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-login-session@example.com'), 'Expire Login Session');
        $bridge = $this->loginBridge($em, $project, Bridge::ACCOUNT_CAUSE_LOGIN);
        $bridge->accounts = [['name' => 'claude', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'kinds' => ['analysis:session'], 'cause' => Bridge::ACCOUNT_CAUSE_LOGIN]];
        $em->flush();
        $session = $this->seedWorkRequest($em, $project, kind: 'session', capability: 'session', createdAt: new \DateTimeImmutable('2026-10-01 11:00:00'), ruleId: 'inbox:start-session', subject: $this->analysis());

        self::assertSame(1, $this->handler(new RecordingWorkSubjectHandler())(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        self::assertSame(WorkRequestState::Expired, $em->find(WorkRequest::class, $session->id)?->state);
    }

    /**
     * A bridge whose only account for the analysis fails, so it reports no such work kind.
     *
     * @param 'login'|null $cause
     */
    public function test_a_login_that_fails_after_the_restart_pass_still_stops_the_timeout(): void
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $project = $this->project($em, $this->user($em, 'expire-late-login@example.com'), 'Expire Late Login');
        $this->loginBridge($em, $project, Bridge::ACCOUNT_CAUSE_LOGIN);
        $request = $this->seedWorkRequest($em, $project, createdAt: new \DateTimeImmutable('2026-10-01 08:00:00'), subject: $this->analysis());
        $subjects = new RecordingWorkSubjectHandler();
        // The restart pass sees no login failure, as when the bridge reports it just after the pass.
        $beforeTheReport = self::createStub(BridgeRepository::class);
        $beforeTheReport->method('findProjectIdsWithLoginFailingAccount')->willReturn([]);

        self::assertSame(0, $this->handler($subjects, $beforeTheReport)(new ExpireSubjectWorkRequestsCommand()));

        $em->clear();
        self::assertSame(WorkRequestState::Open, $em->find(WorkRequest::class, $request->id)?->state);
    }

    private function loginBridge(EntityManagerInterface $em, Project $project, ?string $cause): Bridge
    {
        $bridge = $this->seedBridge($em, $project->owner, projects: [(string) $project->id], lastSeenAt: new \DateTimeImmutable('2026-10-01 11:59:50'));
        $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
        $bridge->workKinds = [];
        $row = ['name' => 'claude', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'kinds' => ['analysis:implement']];
        $bridge->accounts = [null === $cause ? $row : [...$row, 'cause' => $cause]];
        $em->flush();

        return $bridge;
    }

    private function analysis(): WorkSubject
    {
        return new WorkSubject(RecordingWorkSubjectHandler::TYPE, Uuid::v7());
    }

    private function handler(RecordingWorkSubjectHandler $subjects, ?BridgeRepository $bridges = null): ExpireSubjectWorkRequestsHandler
    {
        $withdraw = $this->withdraw($subjects);

        return new ExpireSubjectWorkRequestsHandler(
            $this->service(WorkRequestRepository::class),
            $withdraw,
            new UntakenSubjectWork($this->service(WorkLedger::class), $withdraw),
            $bridges ?? $this->service(BridgeRepository::class),
            $this->service(WorkTakers::class),
            new MockClock(self::NOW),
            120,
        );
    }

    private function withdraw(RecordingWorkSubjectHandler $subjects): WithdrawWorkRequestHandler
    {
        return new WithdrawWorkRequestHandler(
            $this->service(WorkRequestRepository::class),
            $this->service(OutboxWriter::class),
            $this->em(),
            new MockClock(self::NOW),
            $this->service(Auditor::class),
            $this->service(WorkRequestAnnouncer::class),
            new WorkSubjectHandlers([$subjects], new NoCardTitles()),
            $this->service(WorkHolds::class),
            $this->service(BridgeRepository::class),
            $this->service(WorkTakers::class),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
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
