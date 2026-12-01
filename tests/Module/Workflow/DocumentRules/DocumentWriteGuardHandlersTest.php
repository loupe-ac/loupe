<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Exception\DomainErrors;
use App\Module\Bridge\Entity\WorkerRun;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\ValueObject\WorkerRunState;
use App\Module\Review\Command\AddCommentCommand;
use App\Module\Review\Command\AddCommentHandler;
use App\Module\Review\Command\MarkCommentsAddressedCommand;
use App\Module\Review\Command\MarkCommentsAddressedHandler;
use App\Module\Review\Command\ReplyToCommentCommand;
use App\Module\Review\Command\ReplyToCommentHandler;
use App\Module\Review\Command\ReviseDocumentCommand;
use App\Module\Review\Command\ReviseDocumentHandler;
use App\Module\Review\Entity\Comment;
use App\Module\Review\Entity\CommentStatus;
use App\Module\Review\Entity\Document;
use App\Module\Review\Repository\DocumentRepository;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\DocumentWriteGuard;
use App\Module\Workflow\Service\DocumentFactsReader;
use App\Tests\Module\Bridge\Support\CallsAsWorkerRun;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/** The three writes of an agent, with the real guard and a real run credential. */
final class DocumentWriteGuardHandlersTest extends KernelTestCase
{
    use CallsAsWorkerRun;
    use DocumentRuleScenario;

    private Comment $comment;

    #[\Override]
    protected function setUp(): void
    {
        $this->startScenario();
        self::getContainer()->set(DocumentFactsReader::class, $this->factsReader());
        $add = $this->service(AddCommentHandler::class);
        $this->comment = $add(new AddCommentCommand($this->project->owner, $this->subjectDocument(), 1, 'Proposal', '', '', 'Please fix'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        TestDocumentRules::remove($this->rulesDirectory);
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function writes(): iterable
    {
        yield 'a revision' => ['revise'];
        yield 'a reply' => ['reply'];
        yield 'an addressed mark' => ['mark'];
    }

    #[DataProvider('writes')]
    public function test_a_run_of_another_document_writes_nothing(string $write): void
    {
        $this->actAsRunOf($this->request(Uuid::v7()));

        try {
            $this->write($write);
            self::fail('The guard admitted the write.');
        } catch (DomainErrors $e) {
            self::assertSame([DocumentWriteGuard::OTHER_DOCUMENT], array_values($e->errors));
        }

        self::assertSame([1, 1, CommentStatus::Pending->value], $this->written());
    }

    #[DataProvider('writes')]
    public function test_the_live_run_writes(string $write): void
    {
        $this->world->requestChanges();
        $this->pass();
        $this->actAsRunOf($this->rowRequest());

        $this->write($write);

        self::assertNotSame([1, 1, CommentStatus::Pending->value], $this->written());
        self::assertSame('revise' === $write ? 2 : null, $this->existingRow()->answeredVersion);
        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
    }

    #[DataProvider('writes')]
    public function test_a_stopped_run_writes_nothing(string $write): void
    {
        $this->world->requestChanges();
        $this->pass();
        $this->actAsRunOf($this->rowRequest());
        $this->world->covered = true;
        $this->pass();

        $this->expectException(DomainErrors::class);
        try {
            $this->write($write);
        } finally {
            self::assertSame([1, 1, CommentStatus::Pending->value], $this->written());
        }
    }

    #[DataProvider('writes')]
    public function test_each_write_locks_the_project_row_and_then_the_document_row(string $write): void
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();

        $this->write($write);

        $locks = [];
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $query) {
                if (1 === preg_match('/\bFROM (\w+)\b.*\b(FOR (?:UPDATE|NO KEY UPDATE|SHARE|KEY SHARE))\b/s', (string) $query['sql'], $match)) {
                    $locks[] = [$match[1], $match[2]];
                }
            }
        }
        // A revision can change a column of a unique index, so it takes FOR UPDATE on the document at once.
        $documentMode = 'revise' === $write ? 'FOR UPDATE' : DocumentRepository::VERDICT_LOCK;
        self::assertSame([['projects', DocumentRepository::VERDICT_LOCK], ['documents', $documentMode]], \array_slice($locks, 0, 2));
        self::assertNotContains(['projects', 'FOR UPDATE'], $locks);
        if ('revise' !== $write) {
            self::assertNotContains(['documents', 'FOR UPDATE'], $locks);
        }
    }

    private function write(string $write): void
    {
        match ($write) {
            'revise' => ($this->service(ReviseDocumentHandler::class))(new ReviseDocumentCommand($this->subjectDocument(), '# Proposal, revised', 'A revision')),
            'reply' => ($this->service(ReplyToCommentHandler::class))(new ReplyToCommentCommand($this->project->owner, $this->comment, 'Done')),
            'mark' => ($this->service(MarkCommentsAddressedHandler::class))(new MarkCommentsAddressedCommand([$this->comment])),
            default => throw new \LogicException('Unknown write.'),
        };
    }

    /** @return array{int, int, string} the versions of the document, the comments on its first version, and the state of the first comment */
    private function written(): array
    {
        $connection = $this->em()->getConnection();
        $id = $this->documentId->toRfc4122();

        return [
            (int) $connection->fetchOne('SELECT COUNT(*) FROM document_versions WHERE document_id = ?', [$id]),
            (int) $connection->fetchOne('SELECT COUNT(*) FROM comments WHERE version_id = ?', [(string) $this->comment->version->id]),
            (string) $connection->fetchOne('SELECT status FROM comments WHERE id = ?', [(string) $this->comment->id]),
        ];
    }

    private function subjectDocument(): Document
    {
        return $this->em()->find(Document::class, $this->documentId) ?? throw new \LogicException('Stored.');
    }

    private function request(Uuid $documentId): WorkRequest
    {
        $request = new WorkRequest($this->project, 'document', $documentId, null, TestDocumentRules::KIND, null, TestDocumentRules::RULE_ID, $this->clock->now());
        $this->em()->persist($request);
        $this->em()->flush();

        return $request;
    }

    private function actAsRunOf(WorkRequest $request): void
    {
        $run = new WorkerRun(
            project: $this->project,
            bridgeId: Uuid::v4(),
            subjectType: 'document',
            subjectId: $request->subjectId,
            cardNumber: null,
            workKind: TestDocumentRules::KIND,
            state: WorkerRunState::Running,
            runKey: Uuid::v4(),
            sessionId: Uuid::v4(),
            workRequestId: $request->id,
        );
        $this->em()->persist($run);
        $this->em()->flush();
        $this->callAsWorkerRun(
            $run->bridgeId ?? throw new \LogicException('Set.'),
            $run->runKey ?? throw new \LogicException('Set.'),
            $run->sessionId ?? throw new \LogicException('Set.'),
            $this->project->id,
        );
    }
}
