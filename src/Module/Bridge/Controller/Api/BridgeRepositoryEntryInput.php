<?php

declare(strict_types=1);

namespace App\Module\Bridge\Controller\Api;

use App\Module\Bridge\ValueObject\RepositoryEntryState;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The state of the repository file of one followed project on the machine of a bridge. A refusal drops the whole
 * heartbeat, so no limit is under what the CLI cuts to: it counts the characters of a name, and the bytes of a diff.
 */
final class BridgeRepositoryEntryInput
{
    public const int MAX_BRANCH_LENGTH = 255;

    public const int MAX_BLOB_LENGTH = 64;

    public const int MAX_DIFF_LENGTH = 16384;

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public ?string $projectId = null,

        #[Assert\Choice(callback: [RepositoryEntryState::class, 'values'])]
        #[Assert\NotBlank]
        public ?string $state = null,

        #[Assert\Length(max: self::MAX_BRANCH_LENGTH)]
        public ?string $branch = null,

        #[Assert\Length(max: self::MAX_BLOB_LENGTH)]
        public ?string $confirmedBlob = null,

        /** Empty on a pending row when the branch no longer holds the file. */
        #[Assert\Length(max: self::MAX_BLOB_LENGTH)]
        public ?string $pendingBlob = null,

        #[Assert\Length(max: self::MAX_DIFF_LENGTH)]
        public ?string $diff = null,
        /** The diff does not show the whole change. */
        public bool $diffTruncated = false,
    ) {
    }
}
