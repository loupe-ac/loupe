<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Inbox\Entity\InboxItem;
use App\Module\Project\Entity\Project;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The title and the body of the notice of a waiting repository entry change. The body never holds the diff:
 * the repository controls that text, and in Markdown it could add links or look like words of Loupe.
 */
final readonly class RepositoryEntryChangeText
{
    public function __construct(
        private TranslatorInterface $translator,

        #[Autowire(param: 'kernel.default_locale')]
        private string $locale,
    ) {
    }

    public function title(string $bridge): string
    {
        return mb_strimwidth($this->trans('inbox.repository_entry_change.title', ['%bridge%' => $bridge]), 0, InboxItem::MAX_TITLE_LENGTH, '…');
    }

    public function body(Project $project, string $bridge, string $branch, string $pendingBlob): string
    {
        $paragraphs = [$this->trans(
            '' === $pendingBlob ? 'inbox.repository_entry_change.body.removal' : 'inbox.repository_entry_change.body.change',
            ['%bridge%' => MarkdownLiteral::line($bridge)],
        )];
        if ('' !== $branch) {
            $paragraphs[] = $this->trans('inbox.repository_entry_change.body.branch', ['%branch%' => MarkdownLiteral::line($branch)]);
        }
        $paragraphs[] = $this->trans('inbox.repository_entry_change.body.confirm', ['%project%' => $project->slug ?? throw new \LogicException('A stored project has a slug.')]);
        $paragraphs[] = $this->trans('inbox.repository_entry_change.body.closes', []);

        return implode("\n\n", $paragraphs);
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, array $parameters): string
    {
        return $this->translator->trans($key, $parameters, null, $this->locale);
    }
}
