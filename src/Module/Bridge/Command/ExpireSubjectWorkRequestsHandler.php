<?php

declare(strict_types=1);

namespace App\Module\Bridge\Command;

use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\UntakenSubjectWork;
use App\Module\Bridge\Service\WorkTakers;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Workflow\Contract\PersonWork;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Expires the open requests about a subject other than a card that no bridge
 * took in time, so the module of the subject hears of it. A request that fails
 * with no taker expires as soon as no bridge can take it. Open work of a card
 * waits with no time limit, except a session request of a person, which
 * expires here after a short wait. This sweep leaves a request of a held
 * project open, and the end of the hold restarts its time. A request that waits
 * for the login of an account never times out, and its time restarts while it
 * waits. A session request of a person is no exception to its short wait.
 * Answers how many expired.
 */
final readonly class ExpireSubjectWorkRequestsHandler
{
    /** A person who clicks Start a session waits at the screen, so a bridge that goes offline must not open a terminal hours later. */
    public const int SESSION_TIMEOUT_MINUTES = 2;

    public function __construct(
        private WorkRequestRepository $workRequests,
        private WithdrawWorkRequestHandler $withdraw,
        private UntakenSubjectWork $untaken,
        private BridgeRepository $bridges,
        private WorkTakers $workTakers,
        private ClockInterface $clock,

        #[Autowire(param: 'app.bridge.subject_work_timeout_minutes')]
        private int $timeoutMinutes,
    ) {
    }

    public function __invoke(ExpireSubjectWorkRequestsCommand $command): int
    {
        $deadline = $this->clock->now()->modify(\sprintf('-%d minutes', $this->timeoutMinutes));
        $sessionDeadline = $this->clock->now()->modify(\sprintf('-%d minutes', self::SESSION_TIMEOUT_MINUTES));
        $expired = 0;
        $this->restartLoginWaits();
        // First, so a request that is also past the timeout keeps the reason. A bridge that goes quiet sends no event.
        foreach ($this->workRequests->findOpenOfOtherSubjectsThatFailWhenNoTaker() as $request) {
            $expired += (int) $this->untaken->expireWhenUntaken($request);
        }
        foreach ([
            [$deadline, $this->workRequests->findOpenOfOtherSubjectsBefore($deadline), true],
            [$sessionDeadline, $this->workRequests->findOpenOfRulePrefixAndKindBefore(PersonWork::RULE_PREFIX, WorkRequest::SESSION_KIND, $sessionDeadline), false],
        ] as [$requestDeadline, $requests, $waitsForLogin]) {
            foreach ($requests as $request) {
                $id = $request->id ?? throw new \LogicException('A stored request has an id.');
                $expired += (int) ($this->withdraw)(new WithdrawWorkRequestCommand($id, WorkRequestState::Expired, onlyIfOpen: true, deadline: $requestDeadline, outsideLoginWaitOnly: $waitsForLogin));
            }
        }

        return $expired;
    }

    /**
     * The timeout counts the time in which a bridge could take the work. It restarts on each sweep, so the request
     * has nearly the whole timeout left when the login works again and a bridge can claim it.
     */
    private function restartLoginWaits(): void
    {
        $projectIds = array_fill_keys($this->bridges->findProjectIdsWithLoginFailingAccount(), true);
        if ([] === $projectIds) {
            return;
        }

        $now = $this->clock->now();
        foreach ($this->workRequests->findOpenOfOtherSubjectsBefore($now) as $request) {
            $personSession = WorkRequest::SESSION_KIND === $request->kind && str_starts_with($request->ruleId, PersonWork::RULE_PREFIX);
            if (!$personSession && isset($projectIds[(string) $request->project->id]) && $this->workTakers->awaitsLogin($request)) {
                $this->workRequests->restartClockOfOpen($request->id ?? throw new \LogicException('A stored request has an id.'), $now);
            }
        }
    }
}
