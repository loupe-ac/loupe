<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox;

use App\Module\Board\Entity\Card;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Inbox\Entity\InboxAccountLogin;
use App\Module\Inbox\Repository\InboxAccountLoginRepository;
use App\Module\Project\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A bridge whose only account for `implement` lost its login, so the bridge reports no such work kind.
 *
 * @phpstan-import-type AccountRow from Bridge
 */
trait AccountLoginScenario
{
    private const string NOW = '2026-10-16 12:00:00';

    /** @return AccountRow */
    private static function failingForAnotherCause(): array
    {
        $row = self::loginFailing();
        unset($row['cause']);

        return $row;
    }

    /** @return AccountRow */
    private static function loginFailing(string $account = 'claude'): array
    {
        return ['name' => $account, 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'kinds' => ['implement'], 'cause' => Bridge::ACCOUNT_CAUSE_LOGIN];
    }

    /** @return AccountRow */
    private static function ready(string $account = 'claude'): array
    {
        return ['name' => $account, 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['implement']];
    }

    private function loginBridge(EntityManagerInterface $em, Project $project, string $name = 'laptop'): Bridge
    {
        $bridge = new Bridge($project->owner, Uuid::v4(), [(string) $project->id], 'b4e39aa7', new \DateTimeImmutable(self::NOW)->modify('-10 seconds'));
        $bridge->name = $name;
        $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
        $bridge->accounts = [self::loginFailing()];
        $em->persist($bridge);
        $em->flush();

        return $bridge;
    }

    private function waitingRequest(EntityManagerInterface $em, Card $card, ?Uuid $targetBridgeId = null): WorkRequest
    {
        $request = new WorkRequest(
            project: $card->project,
            subjectType: 'card',
            subjectId: $card->id ?? throw new \LogicException('A stored card has an id.'),
            cardNumber: $card->number,
            kind: 'implement',
            capability: null,
            ruleId: 'implement-on-entry',
            createdAt: new \DateTimeImmutable('2026-10-16 11:30:00'),
        );
        $request->targetBridgeId = $targetBridgeId;
        $em->persist($request);
        $em->flush();

        return $request;
    }

    /** @return list<InboxAccountLogin> */
    private function loginEpisodes(): array
    {
        $repository = self::getContainer()->get(InboxAccountLoginRepository::class);
        self::assertInstanceOf(InboxAccountLoginRepository::class, $repository);

        return array_values($repository->findBy([], ['startedAt' => 'ASC', 'id' => 'ASC']));
    }
}
