<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

/** The selection that the `document:` map of a request action makes among the documents of a card. Board implements it. */
interface StageDocumentSelector
{
    /** @return list<DocumentFacts> the documents with the tag, and with the status when one is given */
    public function select(Facts $facts, string $tag, ?string $status): array;
}
