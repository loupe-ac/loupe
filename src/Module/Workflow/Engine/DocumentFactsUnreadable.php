<?php

declare(strict_types=1);

namespace App\Module\Workflow\Engine;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * A fact source of a document failed. A document has no sweep, so the pass throws after its commit,
 * and the transport delivers the message again, once a minute, until the read works.
 */
final class DocumentFactsUnreadable extends RecoverableMessageHandlingException
{
    private const int RETRY_DELAY_MILLISECONDS = 60_000;

    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous, retryDelay: self::RETRY_DELAY_MILLISECONDS);
    }
}
