<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** Stops a worker that no longer serves its document. */
interface DocumentWriteGuard
{
    public const string OTHER_DOCUMENT = 'workflow.document_write.error.other_document';

    public const string RUN_STOPPED = 'workflow.document_write.error.run_stopped';

    /** The facts cannot be read now, so the same call can pass later. */
    public const string RUN_UNVERIFIED = 'workflow.document_write.error.run_unverified';

    /**
     * Call it inside the transaction that writes, after the project row lock and the document row lock.
     * Answers the translation key of a refusal, or null. With a version number, an admitted document run gets that
     * version stored as its answer, so call it with a number only when no later check can refuse the write,
     * and flush in the same transaction.
     */
    public function admit(Uuid $documentId, ?int $newVersion): ?string;
}
