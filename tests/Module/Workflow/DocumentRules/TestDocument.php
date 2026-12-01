<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Workflow\Contract\DocumentVerdict;
use App\Module\Workflow\Contract\DocumentVerdictLog;
use App\Module\Workflow\Contract\VerdictReplacement;
use Symfony\Component\Uid\Uuid;

/** The facts of the test document rule. A test changes the properties between two passes. */
final class TestDocument implements DocumentVerdictLog
{
    public bool $changesRequested = false;

    public bool $covered = false;

    public bool $bridgeRegistered = true;

    public int $newestVersion = 1;

    public ?DocumentVerdict $newestReview = null;

    /** @var array<string, VerdictReplacement> keyed by review id */
    public array $replacements = [];

    /** A new request for changes on the newest version. Answers the review id. */
    public function requestChanges(string $at = '2026-10-02 12:00:00'): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->newestReview = new DocumentVerdict($id, new \DateTimeImmutable($at));
        $this->changesRequested = true;

        return $id;
    }

    /** The verdict of the id ends by a withdrawal or an approval, which is a review of its own. */
    public function end(string $reviewId, VerdictReplacement $by): void
    {
        $this->replacements[$reviewId] = $by;
        $this->changesRequested = false;
        $this->newestReview = new DocumentVerdict(Uuid::v7()->toRfc4122(), new \DateTimeImmutable('2026-10-02 12:30:00'));
    }

    /** A new version has no review, and it ends the stored verdict. */
    public function publishVersion(?string $endedReviewId = null): int
    {
        if (null !== $endedReviewId) {
            $this->replacements[$endedReviewId] = VerdictReplacement::NewVersion;
        }
        $this->changesRequested = false;
        $this->newestReview = null;

        return ++$this->newestVersion;
    }

    #[\Override]
    public function replacementOf(string $reviewId): ?VerdictReplacement
    {
        return $this->replacements[$reviewId] ?? null;
    }
}
