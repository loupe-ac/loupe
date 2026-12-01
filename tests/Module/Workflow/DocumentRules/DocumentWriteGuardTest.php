<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Workflow\Contract\CallerRequest;
use App\Module\Workflow\Contract\CallerWork;
use App\Module\Workflow\Contract\DocumentWriteGuard;
use App\Module\Workflow\Contract\VerdictReplacement;
use App\Module\Workflow\Service\DocumentRunWriteGuard;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DocumentWriteGuardTest extends KernelTestCase
{
    use DocumentRuleScenario;

    private ?CallerRequest $caller = null;

    private string $review;

    #[\Override]
    protected function setUp(): void
    {
        $this->startScenario();
        $this->review = $this->world->requestChanges();
        $this->pass();
        $this->caller = new CallerRequest($this->rowRequest()->id, 'document', $this->documentId);
    }

    #[\Override]
    protected function tearDown(): void
    {
        TestDocumentRules::remove($this->rulesDirectory);
        parent::tearDown();
    }

    public function test_the_live_run_writes_and_its_version_becomes_the_answer(): void
    {
        self::assertNull($this->admit(null));
        self::assertNull($this->existingRow()->answeredVersion, 'A check with no version stores nothing.');

        self::assertNull($this->admit(2));
        $this->em()->flush();
        self::assertSame(2, $this->existingRow()->answeredVersion);

        // The version is now stored, and the run still replies on it.
        self::assertSame(2, $this->world->publishVersion($this->review));
        self::assertNull($this->admit(null));
    }

    public function test_a_call_with_no_run_and_a_run_with_another_subject_pass(): void
    {
        $this->caller = null;
        self::assertNull($this->admit(2));

        $this->caller = new CallerRequest(Uuid::v7(), 'card', Uuid::v7());
        self::assertNull($this->admit(2));
        self::assertNull($this->existingRow()->answeredVersion);
    }

    public function test_a_run_writes_to_no_other_document(): void
    {
        $this->caller = new CallerRequest($this->rowRequest()->id, 'document', Uuid::v7());

        self::assertSame(DocumentWriteGuard::OTHER_DOCUMENT, $this->admit(null));
    }

    public function test_a_run_that_the_row_no_longer_names_is_stopped(): void
    {
        $this->world->requestChanges();
        $this->pass('+1 minute');

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(2));
        self::assertNull($this->existingRow()->answeredVersion);
    }

    public function test_a_run_of_a_row_that_is_not_live_is_stopped(): void
    {
        $this->world->covered = true;
        $this->pass();

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(2));
    }

    /** No pass ran since the change, so only the read of the review log can stop the run. */
    public function test_an_approval_before_the_next_pass_stops_the_run(): void
    {
        $this->world->end($this->review, VerdictReplacement::Approved);

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(2));
    }

    public function test_a_newer_verdict_before_the_next_pass_stops_the_run(): void
    {
        $this->world->requestChanges();

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(null));
    }

    public function test_a_version_of_the_owner_stops_the_run(): void
    {
        $this->world->publishVersion($this->review);

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(null));
    }

    public function test_a_version_or_a_review_after_the_answer_stops_the_run(): void
    {
        self::assertNull($this->admit(2));
        $this->em()->flush();
        $this->world->publishVersion($this->review);
        $this->world->publishVersion();

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(null), 'A later version of the owner ends the answer.');

        $this->world->newestVersion = 2;
        $this->world->requestChanges();

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(null), 'A verdict on the answer ends the run.');
    }

    public function test_a_failed_read_refuses_the_write_for_now_and_never_calls_the_run_stopped(): void
    {
        $this->facts->failure = new \RuntimeException('down');

        self::assertSame(DocumentWriteGuard::RUN_UNVERIFIED, $this->admit(2));
        self::assertNull($this->existingRow()->answeredVersion);

        $this->facts->failure = null;

        self::assertNull($this->admit(2));
    }

    public function test_a_source_that_is_off_stops_the_run(): void
    {
        $this->facts->on = false;

        self::assertSame(DocumentWriteGuard::RUN_STOPPED, $this->admit(null));
    }

    public function test_an_unreported_run_must_call_again_only_where_a_document_run_is_live(): void
    {
        $this->caller = new CallerRequest(null, null, null);
        self::assertSame(DocumentWriteGuard::RUN_UNVERIFIED, $this->admit(null));

        $this->world->covered = true;
        $this->pass();

        self::assertNull($this->admit(null));
    }

    private function admit(?int $newVersion): ?string
    {
        $callerWork = $this->createStub(CallerWork::class);
        $callerWork->method('of')->willReturn($this->caller);

        return new DocumentRunWriteGuard($this->directory(), $callerWork, $this->states(), $this->factsReader(), $this->clock, $this->logger)
            ->admit($this->documentId, $newVersion);
    }
}
