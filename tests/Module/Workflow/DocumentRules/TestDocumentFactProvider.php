<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Workflow\Contract\DocumentFactProvider;
use App\Module\Workflow\Contract\DocumentSnapshot;

final class TestDocumentFactProvider implements DocumentFactProvider
{
    public ?\Throwable $failure = null;

    public bool $on = true;

    public function __construct(
        public readonly TestDocument $document = new TestDocument(),
    ) {
    }

    #[\Override]
    public function factsClass(): string
    {
        return TestDocument::class;
    }

    #[\Override]
    public function isOn(): bool
    {
        return $this->on;
    }

    #[\Override]
    public function build(DocumentSnapshot $document): object
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->document;
    }

    #[\Override]
    public function source(): string
    {
        return 'workflow.source.board';
    }
}
