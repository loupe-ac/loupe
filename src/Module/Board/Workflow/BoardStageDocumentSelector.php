<?php

declare(strict_types=1);

namespace App\Module\Board\Workflow;

use App\Module\Workflow\Contract\DocumentFacts;
use App\Module\Workflow\Contract\Facts;
use App\Module\Workflow\Contract\StageDocumentSelector;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(StageDocumentSelector::class)]
final readonly class BoardStageDocumentSelector implements StageDocumentSelector
{
    #[\Override]
    public function select(Facts $facts, string $tag, ?string $status): array
    {
        return array_values(array_filter(
            $facts->get(DocumentsFacts::class)->documents,
            static fn (DocumentFacts $document): bool => \in_array($tag, $document->tags, true) && (null === $status || $status === $document->status),
        ));
    }
}
