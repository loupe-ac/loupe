<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Board\Entity\Card;
use App\Module\Board\Event\CardChanged;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Project\Entity\Project;
use Psr\EventDispatcher\EventDispatcherInterface;

/** An item that opens or closes can change the state of the cards it names, so their tiles redraw. */
final readonly class InboxCardTileRefresher
{
    public function __construct(
        private EventDispatcherInterface $events,
    ) {
    }

    /** Call it after the commit that opened or closed the items. */
    public function refresh(InboxItem ...$items): void
    {
        foreach ($items as $item) {
            $this->refreshCards($item->project, array_values(array_map(static fn (InboxItemCard $link): Card => $link->card, $item->cards->toArray())));
        }
    }

    /**
     * For a caller that also unlinked cards, which their items no longer name. Call it after the commit.
     *
     * @param list<Card> $cards cards of the project
     */
    public function refreshCards(Project $project, array $cards): void
    {
        foreach ($cards as $card) {
            $this->events->dispatch(new CardChanged(
                $project->id ?? throw new \LogicException('Project has no id.'),
                $card->id ?? throw new \LogicException('Card has no id.'),
                CardChanged::UPDATED,
                false,
            ));
        }
    }
}
