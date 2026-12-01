<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Workflow\Contract\Facts;

final readonly class TestBridgeRegistered extends TestDocumentLeaf
{
    #[\Override]
    public static function key(): string
    {
        return 'test.document.bridge_registered';
    }

    #[\Override]
    public function evaluate(Facts $facts, array $params): bool
    {
        return self::document($facts)->bridgeRegistered;
    }
}
