<?php

declare(strict_types=1);

namespace App\Module\Workflow\Service;

use App\Module\Workflow\Contract\DocumentFactProvider;
use App\Module\Workflow\Contract\DocumentSnapshot;
use App\Module\Workflow\Contract\Facts;
use App\Module\Workflow\Contract\Unreadable;
use App\Module\Workflow\Contract\UnreadableKind;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Reads what the engine knows about one document: the facts of every document fact provider. */
final readonly class DocumentFactsReader
{
    private const string SAVEPOINT = 'workflow_document_fact_provider';

    /** @param iterable<DocumentFactProvider> $providers */
    public function __construct(
        #[AutowireIterator(DocumentFactProvider::TAG)]
        private iterable $providers,
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    public function read(DocumentSnapshot $document, \DateTimeImmutable $now): Facts
    {
        $provided = [];
        foreach ($this->providers as $provider) {
            $class = $provider->factsClass();
            if (isset($provided[$class])) {
                throw new \LogicException(\sprintf('Two workflow document fact providers give "%s".', $class));
            }
            $provided[$class] = $this->provided($provider, $document);
        }

        return new Facts(now: $now, slot: null, parentSlot: null, pullRequest: null, provided: $provided, projectId: $document->projectId);
    }

    /** One savepoint for each provider, so a database error leaves the transaction of the caller usable. */
    private function provided(DocumentFactProvider $provider, DocumentSnapshot $document): object
    {
        if (!$provider->isOn()) {
            return new Unreadable(UnreadableKind::Off, $provider->source());
        }
        $savepoint = $this->connection->isTransactionActive();
        if ($savepoint) {
            $this->connection->createSavepoint(self::SAVEPOINT);
        }
        try {
            $facts = $provider->build($document);
            if ($savepoint) {
                $this->connection->releaseSavepoint(self::SAVEPOINT);
            }

            return $facts;
        } catch (\Throwable $e) {
            if ($savepoint) {
                $this->connection->rollbackSavepoint(self::SAVEPOINT);
                $this->connection->releaseSavepoint(self::SAVEPOINT);
            }
            $this->logger->error('workflow.fact_source_failed', [
                'documentId' => $document->documentId->toRfc4122(),
                'source' => $provider->source(),
                'exception' => $e,
            ]);

            return new Unreadable(UnreadableKind::Failed, $provider->source(), $e);
        }
    }
}
