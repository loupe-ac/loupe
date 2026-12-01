<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Workflow\Contract\CoversDocument;
use App\Module\Workflow\Contract\Facts;

final readonly class TestCovered extends TestDocumentLeaf implements CoversDocument
{
    #[\Override]
    public static function key(): string
    {
        return 'test.document.covered';
    }

    #[\Override]
    public function evaluate(Facts $facts, array $params): bool
    {
        return self::document($facts)->covered;
    }
}
