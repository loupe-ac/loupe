<?php

declare(strict_types=1);

namespace App\Module\Bridge\Workflow;

use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Workflow\Contract\LiveRuleDocument;
use App\Module\Workflow\Contract\LiveRuleWork;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

#[AsAlias(LiveRuleWork::class)]
final readonly class BridgeLiveRuleWork implements LiveRuleWork
{
    public function __construct(
        private WorkRequestRepository $workRequests,
    ) {
    }

    #[\Override]
    public function documentOf(Uuid $cardId, string $ruleId): ?LiveRuleDocument
    {
        foreach ($this->workRequests->findLiveForCard($cardId) as $request) {
            if ($request->ruleId === $ruleId) {
                return new LiveRuleDocument($request->context->documentId);
            }
        }

        return null;
    }
}
