<?php

declare(strict_types=1);

namespace App\Module\Inbox\Entity;

use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Project\Entity\Project;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ties a notice to a change of the repository entries that waits on one bridge, and keeps what the owner reads.
 * The pending blob never changes, so a confirmation from the item names the version the owner read.
 */
#[ORM\Entity(repositoryClass: InboxRepositoryEntryChangeRepository::class)]
#[ORM\Table(name: 'inbox_repository_entry_changes')]
// One open change per project and bridge. The predicate is written the way Postgres stores it.
#[ORM\UniqueConstraint(name: 'uniq_inbox_repository_entry_changes_open', columns: ['project_id', 'bridge_owner_id', 'bridge_id'], options: ['where' => '(ended_at IS NULL)'])]
class InboxRepositoryEntryChange
{
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\Id]
    public private(set) ?Uuid $id = null;

    /** Set once the change no longer waits, or a newer blob replaced it. A dismissed notice stays open until then. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $endedAt = null;

    public function __construct(
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[ORM\ManyToOne(targetEntity: Project::class)]
        public readonly Project $project,

        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[ORM\OneToOne(targetEntity: InboxItem::class)]
        public readonly InboxItem $item,

        /** With the bridge id, the key of the bridge. No foreign key, because the notice outlives the bridge row. */
        #[ORM\Column(type: UuidType::NAME)]
        public readonly Uuid $bridgeOwnerId,

        #[ORM\Column(type: UuidType::NAME)]
        public readonly Uuid $bridgeId,

        /** Empty for a change that removes the confirmed copy. */
        #[ORM\Column(length: 64)]
        public readonly string $pendingBlob,

        #[ORM\Column]
        public readonly \DateTimeImmutable $startedAt,

        #[ORM\Column(length: 255)]
        public string $branch,

        #[ORM\Column(length: 64)]
        public string $confirmedBlob,

        /** Text that the repository controls, so a page shows it as literal text. */
        #[ORM\Column(type: Types::TEXT)]
        public string $diff,

        #[ORM\Column]
        public bool $diffTruncated,
    ) {
        if (InboxItemKind::Notice !== $item->kind) {
            throw new \InvalidArgumentException('A repository entry change belongs to a notice.');
        }
    }

    /** Names what the notice shows of the change. A heartbeat rewrites it in place, so a confirmation sends back the one its page showed. */
    public function shownDigest(): string
    {
        return hash('sha256', json_encode([$this->pendingBlob, $this->confirmedBlob, $this->branch, $this->diff, $this->diffTruncated], \JSON_THROW_ON_ERROR));
    }
}
