<?php

declare(strict_types=1);

namespace App\Module\Review\Service;

use App\Module\Review\Entity\Document;
use App\Module\Review\Repository\DocumentRepository;
use App\Module\Workflow\Contract\DocumentDirectory;
use App\Module\Workflow\Contract\DocumentSnapshot;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

#[AsAlias(DocumentDirectory::class)]
final readonly class ReviewDocumentDirectory implements DocumentDirectory
{
    public function __construct(
        private DocumentRepository $documents,
    ) {
    }

    #[\Override]
    public function find(Uuid $documentId): ?DocumentSnapshot
    {
        $document = $this->documents->find($documentId);

        return null === $document ? null : self::snapshot($document);
    }

    #[\Override]
    public function lock(Uuid $documentId): ?DocumentSnapshot
    {
        $document = $this->documents->find($documentId);
        if (null === $document) {
            return null;
        }
        $this->documents->lockForVerdict($document);

        return self::snapshot($document);
    }

    private static function snapshot(Document $document): DocumentSnapshot
    {
        return new DocumentSnapshot(
            $document->project->id ?? throw new \LogicException('A persisted project has an id.'),
            $document->id ?? throw new \LogicException('A persisted document has an id.'),
        );
    }
}
