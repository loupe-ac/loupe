<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The title and the body of an expiry notice. A bridge reads a new date of a ready account once a day, so the date can
 * pass while the notice is open, and the text then speaks of the past.
 */
final readonly class AccountLoginExpiryText
{
    public function __construct(
        private TranslatorInterface $translator,

        #[Autowire(param: 'kernel.default_locale')]
        private string $locale,
    ) {
    }

    public function title(string $account, string $bridge, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): string
    {
        return $this->translator->trans(
            'inbox.account_login_expiry.title.'.self::tense($expiresAt, $now),
            ['%account%' => $account, '%bridge%' => $bridge, '%date%' => self::utc($expiresAt)->format('Y-m-d')],
            null,
            $this->locale,
        );
    }

    public function body(string $account, string $bridge, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): string
    {
        $names = ['%account%' => MarkdownLiteral::line($account), '%bridge%' => MarkdownLiteral::line($bridge)];
        $when = ['%date%' => self::utc($expiresAt)->format('Y-m-d'), '%time%' => self::utc($expiresAt)->format('H:i')];

        return $this->translator->trans('inbox.account_login_expiry.body.intro.'.self::tense($expiresAt, $now), $names + $when, null, $this->locale)
            ."\n\n".$this->translator->trans('inbox.account_login_expiry.body.remedy', $names, null, $this->locale)
            ."\n\n".$this->translator->trans('inbox.account_login_expiry.body.closes', [], null, $this->locale);
    }

    /** @return 'upcoming'|'past' */
    private static function tense(\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): string
    {
        return $expiresAt > $now ? 'upcoming' : 'past';
    }

    private static function utc(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }
}
