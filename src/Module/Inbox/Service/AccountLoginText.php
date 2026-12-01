<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Board\Entity\Card;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The title and the body of a login alert. */
final readonly class AccountLoginText
{
    public function __construct(
        private TranslatorInterface $translator,

        #[Autowire(param: 'kernel.default_locale')]
        private string $locale,
    ) {
    }

    public function title(string $account, string $bridge, int $cards): string
    {
        return $this->translator->trans('inbox.account_login.title', ['%account%' => $account, '%bridge%' => $bridge, '%count%' => $cards], null, $this->locale);
    }

    /** @param list<Card> $cards the cards that wait for the account, in the order to show */
    public function body(string $account, string $bridge, array $cards): string
    {
        $names = ['%account%' => MarkdownLiteral::line($account), '%bridge%' => MarkdownLiteral::line($bridge)];
        $lines = array_map(
            fn (Card $card): string => '- '.$this->translator->trans('inbox.account_login.body.card', ['%number%' => $card->number, '%title%' => MarkdownLiteral::line($card->title)], null, $this->locale),
            $cards,
        );
        $waiting = [] === $lines
            ? $this->translator->trans('inbox.account_login.body.no_cards', [], null, $this->locale)
            : $this->translator->trans('inbox.account_login.body.cards', [], null, $this->locale)."\n\n".implode("\n", $lines);

        return $this->translator->trans('inbox.account_login.body.intro', $names, null, $this->locale)
            ."\n\n".$this->translator->trans('inbox.account_login.body.remedy', $names, null, $this->locale)
            ."\n\n".$waiting;
    }
}
