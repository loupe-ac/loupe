<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

/**
 * Facts that hold the verdicts of a document. The engine reads them to name the verdict that a run serves,
 * and to tell what replaced it. Without them, no document rule serves a verdict and no run writes.
 */
interface DocumentVerdictLog
{
    /** The number of the newest version. */
    public int $newestVersion { get; }

    /** The newest review of the newest version, or null when that version has none. */
    public ?DocumentVerdict $newestReview { get; }

    /** What ended the stored verdict, or null while it stands or only a newer request for changes came after it. */
    public function replacementOf(string $reviewId): ?VerdictReplacement;
}
