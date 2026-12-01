<?php

declare(strict_types=1);

namespace App\Module\Workflow\Engine;

/**
 * A fact source of a document failed. A document has no sweep, so the pass throws after its commit,
 * and the transport delivers the message again.
 */
final class DocumentFactsUnreadable extends \RuntimeException
{
}
