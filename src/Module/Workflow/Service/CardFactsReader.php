<?php

declare(strict_types=1);

namespace App\Module\Workflow\Service;

use App\Module\Workflow\Contract\CardSnapshot;
use App\Module\Workflow\Contract\Facts;
use App\Module\Workflow\Contract\Unreadable;
use App\Module\Workflow\Contract\UnreadableKind;
use Psr\Log\LoggerInterface;

/** The facts of a card as a rule pass reads them. A caller that judges a card rule reads them here, so it cannot disagree with the engine. */
final readonly class CardFactsReader
{
    public function __construct(
        private FactsBuilder $factsBuilder,
        private LoggerInterface $logger,
    ) {
    }

    /** Logs each source that failed, unless it had already failed in the previous build of this evaluation. A source that is off is not an error. */
    public function read(CardSnapshot $card, \DateTimeImmutable $now, ?Facts $previous = null): Facts
    {
        $facts = $this->factsBuilder->build($card, $now);
        foreach ($facts->provided as $class => $provided) {
            if ($provided instanceof Unreadable && UnreadableKind::Failed === $provided->kind
                && UnreadableKind::Failed !== $previous?->unreadable($class)?->kind) {
                $this->logger->error('workflow.fact_source_failed', [
                    'cardId' => $card->id->toRfc4122(),
                    'source' => $provided->source,
                    'exception' => $provided->cause,
                ]);
            }
        }

        return $facts;
    }
}
