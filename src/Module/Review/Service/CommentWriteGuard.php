<?php

declare(strict_types=1);

namespace App\Module\Review\Service;

use App\Exception\DomainErrors;
use App\Module\Review\Entity\Comment;
use App\Module\Review\Repository\CommentRepository;
use App\Module\Review\Repository\DocumentVersionRepository;

final readonly class CommentWriteGuard
{
    public function __construct(
        private CommentRepository $comments,
        private DocumentVersionRepository $documentVersions,
    ) {
    }

    public function lockAndCheck(Comment $comment, string $field): ?DomainErrors
    {
        return $this->check($comment, $field, $this->comments->lockAndRefreshState($comment));
    }

    /** For a caller that holds the document row lock already. It takes no lock, so it never raises that one. */
    public function checkLocked(Comment $comment, string $field): ?DomainErrors
    {
        return $this->check($comment, $field, $this->comments->refreshState($comment));
    }

    private function check(Comment $comment, string $field, bool $found): ?DomainErrors
    {
        if (!$found) {
            return new DomainErrors([$field => 'comment.error.not_found']);
        }
        if ($comment->isDeleted) {
            return new DomainErrors([$field => 'comment.error.deleted']);
        }
        if (!$this->documentVersions->findLatest($comment->version->document)->id?->equals($comment->version->id)) {
            return new DomainErrors([$field => 'review.document.comment.error.stale_version']);
        }

        return null;
    }
}
