<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service\Dev;

use App\DevSeed\DevSeederInterface;
use App\DevSeed\DevSeedId;
use App\DevSeed\SeedContext;
use App\Module\Account\Entity\User;
use App\Module\Admin\Service\Dev\DevFeatureFlagSeeder;
use App\Module\Board\Entity\Card;
use App\Module\Board\Entity\CardDocument;
use App\Module\Board\Entity\CardPullRequest;
use App\Module\Board\Entity\CardSiteReviewComment;
use App\Module\Board\Repository\CardRepository;
use App\Module\Board\Repository\CardSiteReviewCommentRepository;
use App\Module\Board\Service\Dev\DevBoardSeeder;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkerRun;
use App\Module\Bridge\Entity\WorkerRunOutputChunk;
use App\Module\Bridge\Entity\WorkerRunStateChange;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Service\Dev\DevBridgeSeeder;
use App\Module\Bridge\ValueObject\RepositoryEntryState;
use App\Module\Bridge\ValueObject\WorkerRunKind;
use App\Module\Bridge\ValueObject\WorkerRunState;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Bridge\ValueObject\WorkSubject;
use App\Module\Inbox\Entity\InboxAccountLogin;
use App\Module\Inbox\Entity\InboxAccountLoginExpiry;
use App\Module\Inbox\Entity\InboxAction;
use App\Module\Inbox\Entity\InboxActionKind;
use App\Module\Inbox\Entity\InboxAsk;
use App\Module\Inbox\Entity\InboxAskItem;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxBridgeOutage;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxConfidence;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Inbox\Entity\InboxItemDocument;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Entity\InboxRepositoryEntryChange;
use App\Module\Inbox\Entity\InboxReview;
use App\Module\Inbox\Entity\InboxReviewVerdict;
use App\Module\Inbox\Repository\InboxAccountLoginExpiryRepository;
use App\Module\Inbox\Repository\InboxAccountLoginRepository;
use App\Module\Inbox\Repository\InboxActionRepository;
use App\Module\Inbox\Repository\InboxBridgeOutageRepository;
use App\Module\Inbox\Repository\InboxItemRepository;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Inbox\Repository\InboxReviewRepository;
use App\Module\Inbox\Service\AccountLoginExpiryText;
use App\Module\Inbox\Service\AccountLoginText;
use App\Module\Inbox\Service\InboxSearchIndexer;
use App\Module\Inbox\Service\MarkdownLiteral;
use App\Module\Inbox\Service\RepositoryEntryChangeText;
use App\Module\Project\Entity\Project;
use App\Module\Project\Repository\ProjectRepository;
use App\Module\Project\Service\Dev\DevProjectSeeder;
use App\Module\Review\Entity\Document;
use App\Module\Review\Repository\DocumentRepository;
use App\Module\Review\Service\Dev\DevDocumentSeeder;
use App\Module\SiteReview\Entity\SiteReviewComment;
use App\Module\SiteReview\Service\Dev\DevSiteFeedbackSeeder;
use App\Module\Workflow\Contract\CardEvaluations;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes the open and completed requests of the dev project, and the links
 * that tie a card to its document and to its site feedback. It lives in Inbox
 * because only Board, Inbox, Readiness and AgentReview may import Board.
 *
 * It writes every request directly, so they exist whatever inbox.enabled
 * says. The wait item of the onboarding card is the one exception: the
 * workflow engine opens it, and only while the flag is on.
 *
 * Each ask, item and link is found or written on its own, so a re-seed restores
 * whichever one is missing and joins it to the records that remain.
 */
#[When('dev')]
#[When('test')]
final readonly class DevInboxSeeder implements DevSeederInterface
{
    public const string KEY = 'inbox';

    public const string MARKER_TITLE = 'How should checkout retries work?';

    private const string CLI_VERSION = 'b4e39aa7';

    public function __construct(
        private EntityManagerInterface $em,
        private ProjectRepository $projects,
        private CardRepository $cards,
        private DocumentRepository $documents,
        private InboxItemRepository $inboxItems,
        private InboxReviewRepository $inboxReviews,
        private InboxActionRepository $inboxActions,
        private BridgeRepository $bridges,
        private CardSiteReviewCommentRepository $cardSiteReviewComments,
        private InboxSearchIndexer $inboxSearch,
        private CardEvaluations $evaluations,
        private InboxBridgeOutageRepository $inboxBridgeOutages,
        private TranslatorInterface $translator,
        private InboxRepositoryEntryChangeRepository $inboxRepositoryEntryChanges,
        private RepositoryEntryChangeText $entryChangeText,
        private InboxAccountLoginRepository $inboxAccountLogins,
        private AccountLoginText $accountLoginText,
        private InboxAccountLoginExpiryRepository $inboxAccountLoginExpiries,
        private AccountLoginExpiryText $accountLoginExpiryText,

        #[Autowire(param: 'kernel.default_locale')]
        private string $locale,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[\Override]
    public function dependsOn(): array
    {
        return [DevBoardSeeder::KEY, DevDocumentSeeder::KEY, DevSiteFeedbackSeeder::KEY, DevFeatureFlagSeeder::KEY];
    }

    #[\Override]
    public function seed(SeedContext $context): void
    {
        $project = $this->projects->find(DevProjectSeeder::devProjectId())
            ?? throw new \LogicException('The dev project does not exist.');
        $owner = $context->devUser();
        $reviewer = $context->adminUser();

        $checkout = $this->card('checkout');
        $history = $this->card('history');
        $columnRules = $this->card('column-rules');
        $onboarding = $this->card('onboarding');
        $basket = $this->card('empty-basket');
        $historyDocument = $this->document('worker-run-history');
        $rulesDocument = $this->document('column-rules');
        $handoffDocument = $this->document('first-handoff');

        $this->linkDocument($context, $onboarding, $handoffDocument);
        $this->linkFeedback($checkout, $basket);

        $items = [
            ...$this->seedOpenRequests($context, $project, $checkout, $history, $columnRules, $onboarding, $historyDocument, $rulesDocument),
            ...$this->seedCompleted($context, $project, $reviewer, $rulesDocument),
            ...$this->seedSessionPromptItems($context, $project, $owner, $onboarding),
            ...$this->seedCommandRuns($context, $project, $owner, $onboarding),
            ...$this->seedApiKeyNotices($context, $project),
            // Last, so the numbers of the other items of a fresh database stay as they are.
            $this->seedBridgeOutageNotice($context, $project, [$checkout, $history]),
            // After the notice, for the same reason.
            $this->seedReplacedCommand($context, $project, $onboarding),
            // After it, for the same reason.
            ...$this->seedRepositoryEntryChanges($context, $project, $owner),
            // After them, for the same reason.
            $this->seedLoginAlert($context, $project, $owner, $checkout),
            // After the alert, which stores the bridge and writes its account rows again on each run.
            $this->seedLoginExpiryNotice($context, $project),
        ];
        $this->em->flush();

        // The vector holds the titles of the linked cards, so a restored link needs it too.
        foreach ($items as $item) {
            $this->inboxSearch->index($item);
        }

        $this->evaluations->forCards(array_map(
            static fn (Card $card): Uuid => $card->id ?? throw new \LogicException('A stored card has an id.'),
            $this->cards->findBy(['project' => $project]),
        ), self::class);
    }

    private function card(string $slug): Card
    {
        return $this->cards->find(DevBoardSeeder::cardId($slug)) ?? throw new \LogicException(\sprintf('The card %s does not exist.', $slug));
    }

    private function document(string $slug): Document
    {
        return $this->documents->find(DevDocumentSeeder::documentId($slug)) ?? throw new \LogicException(\sprintf('The document %s does not exist.', $slug));
    }

    private function linkDocument(SeedContext $context, Card $card, Document $document): void
    {
        if (!$card->documents->exists(static fn (int $key, CardDocument $link): bool => $link->document === $document)) {
            $card->documents->add(new CardDocument($card, $document, $context->at(1_800)));
            $this->em->flush();
        }
    }

    /** The site comments sit on the checkout card, and the resolved one on a finished card. */
    private function linkFeedback(Card $checkout, Card $basket): void
    {
        foreach (DevSiteFeedbackSeeder::SLUGS as $slug) {
            $comment = $this->em->find(SiteReviewComment::class, DevSiteFeedbackSeeder::commentId($slug));
            if (!$comment instanceof SiteReviewComment || $this->cardSiteReviewComments->findOneBy(['comment' => $comment]) instanceof CardSiteReviewComment) {
                continue;
            }

            // The resolved comment sits on a finished site-review card, because finishing resolves it.
            $this->em->persist('wording' === $slug ? new CardSiteReviewComment($basket, $comment, true, $basket->title) : new CardSiteReviewComment($checkout, $comment));
        }
        $this->em->flush();
    }

    /** @return list<InboxItem> */
    private function seedOpenRequests(SeedContext $context, Project $project, Card $checkout, Card $history, Card $columnRules, Card $onboarding, Document $historyDocument, Document $rulesDocument): array
    {
        $retries = $this->item($context, 'retries', $project, InboxItemKind::Question, self::MARKER_TITLE, true, 360, [
            'body' => 'The new checkout can retry a failed payment automatically, or leave the next attempt to the customer. Which behavior should I implement?',
            'options' => ['Retry once, then let the customer decide', 'Always let the customer retry'],
            'freeText' => true,
        ]);
        $retries->label = 'ordering';
        $retries->defaultsAt = $context->at(0)->modify('+20 hours');
        $retries->recommendedOption = 1;
        $retries->confidence = InboxConfidence::Moderate;
        $retries->optionCosts = ['An unexpected second charge attempt can confuse customers', 'A customer who leaves the page never pays'];
        $retries->details = [
            'Evidence' => 'Support logged **31 abandoned payments** last month, 9 of them after a card decline.',
            'Risk' => 'A silent retry can charge twice when the first attempt only looks failed.',
        ];
        $this->em->flush();
        $this->linkCard($retries, $checkout);
        $this->ask($context, 'retries', $project, [$retries], 360, 'Working on the **checkout** card. I need one decision before I write the recovery flow.', DevSeedId::of('bridge/bridge/ask-retries'));

        $runHistory = $this->item($context, 'run-history', $project, InboxItemKind::Review, 'Worker run history is ready to review', false, 720, [
            'body' => 'Two sections changed. One comment needs your confirmation before I carry on.',
        ]);
        $this->linkCard($runHistory, $history);
        $this->linkDocumentToItem($runHistory, $historyDocument);
        $this->review($runHistory, $historyDocument);

        $pullRequest = $this->item($context, 'pull-request', $project, InboxItemKind::Review, 'Review pull request 438', true, 7_200, [
            'body' => 'The subscription migration is ready. Approving here records your decision; it posts no review to the code host.',
        ]);
        $this->linkCard($pullRequest, $checkout);
        $url = DevBoardSeeder::pullRequestUrl(438);
        $this->review($pullRequest, $checkout->pullRequests->findFirst(static fn (int $key, CardPullRequest $link): bool => $url === $link->url) ?? throw new \LogicException('The checkout card has no link to pull request 438.'));
        $this->ask($context, 'run-history', $project, [$runHistory, $pullRequest], 720, 'The plan and the pull request are both ready for you. Either order is fine.', null);

        $rules = $this->item($context, 'column-rules', $project, InboxItemKind::Review, 'Safer column changes', false, 2_280, [
            'body' => 'Tester has a design specification for you. It settles what a rename does to a rule that points at the column.',
        ]);
        $this->linkCard($rules, $columnRules);
        $this->linkDocumentToItem($rules, $rulesDocument);
        $this->review($rules, $rulesDocument);
        $this->ask($context, 'column-rules', $project, [$rules], 2_280, 'A specification rather than code. Read it when the board work settles.', DevSeedId::of('bridge/bridge/ask-column-rules'));

        // No ask holds this one, so it is the open item the list shows on its own.
        $handoff = $this->item($context, 'handoff', $project, InboxItemKind::Todo, 'Give the first handoff a quick look', true, 3_600, [
            'body' => 'Read the first useful handoff document and confirm that the first five minutes feel clear. Leave a note if a step still needs work.',
        ]);
        $this->linkCard($handoff, $onboarding);
        $this->em->flush();

        return [$retries, $runHistory, $pullRequest, $rules, $handoff];
    }

    /**
     * The completed queue: an answer, a decline, a recorded review verdict, and
     * a to-do left open inside a closed ask, which is where the loose row and
     * its jump link come from.
     *
     * @return list<InboxItem>
     */
    private function seedCompleted(SeedContext $context, Project $project, User $reviewer, Document $rulesDocument): array
    {
        $answered = $this->item($context, 'answered', $project, InboxItemKind::Question, 'Which database should the export read from?', true, 172_800, [
            'body' => 'The replica lags by a few seconds. The primary is always current and costs more.',
            'options' => ['The read replica', 'The primary'],
            'freeText' => true,
        ], static function (InboxItem $item) use ($context): void {
            $item->state = InboxItemState::Resolved;
            $item->closedBy = InboxCloser::Owner;
            $item->selectedOptions = [0];
            $item->note = 'A few seconds of lag is fine for an export.';
            $item->closedAt = $context->at(172_800 - 1_800);
        });

        $declined = $this->item($context, 'declined', $project, InboxItemKind::Todo, 'Write the release notes for 1.4', true, 172_740, [
            'body' => 'A short summary of the export work, for the changelog.',
        ], static function (InboxItem $item) use ($context): void {
            $item->state = InboxItemState::Declined;
            $item->closedBy = InboxCloser::Owner;
            $item->note = 'Someone else writes the notes this cycle. Ask again at 1.5.';
            $item->closedAt = $context->at(172_800 - 2_700);
        });
        $this->ask($context, 'export-source', $project, [$answered, $declined], 172_800, 'Two things before I open the export pull request.', DevSeedId::of('bridge/bridge/ask-export-source'), $context->at(172_800 - 2_700));

        $reviewed = $this->item($context, 'reviewed', $project, InboxItemKind::Review, 'Column rules specification is ready', true, 259_200, [
            'body' => 'It answers what a rename does to a rule that points at the column.',
        ], static function (InboxItem $item) use ($context): void {
            $item->state = InboxItemState::Resolved;
            $item->closedBy = InboxCloser::Owner;
            $item->note = 'Say what happens to a rule whose column is deleted rather than renamed.';
            $item->closedAt = $context->at(259_200 - 7_200);
        });
        $this->review($reviewed, $rulesDocument, static function (InboxReview $review) use ($context, $reviewer): void {
            $review->verdict = InboxReviewVerdict::ChangesRequested;
            $review->reviewer = $reviewer;
            $review->submittedAt = $context->at(259_200 - 7_200);
            $review->reviewedVersionNumber = 1;
        });

        $leftOpen = $this->item($context, 'left-open', $project, InboxItemKind::Todo, 'Check the export against a real customer file', false, 259_140, [
            'body' => 'Nobody waits on this one, and it is still worth doing.',
        ]);
        $this->ask($context, 'spec-ready', $project, [$reviewed, $leftOpen], 259_200, 'The specification is ready to read.', DevSeedId::of('bridge/bridge/ask-spec-ready'), $context->at(259_200 - 7_200));
        $keyed = $this->item($context, 'answered-by-key', $project, InboxItemKind::Question, 'Should the nightly import keep the old schema?', true, 90_000, [
            'body' => 'The old schema still feeds one report.',
            'options' => ['Keep it', 'Drop it'],
            'freeText' => true,
        ], static function (InboxItem $item) use ($context): void {
            $item->state = InboxItemState::Resolved;
            $item->closedBy = InboxCloser::OwnerThroughApiKey;
            $item->closedApiKeyId = DevSeedId::of('inbox/api-key/weekly-ci');
            $item->closedApiKeyName = 'Weekly CI';
            $item->selectedOptions = [0];
            $item->closedAt = $context->at(90_000 - 600);
        });
        $this->ask($context, 'keyed-answer', $project, [$keyed], 90_000, 'One question about the nightly import.', DevSeedId::of('bridge/bridge/ask-keyed-answer'), $context->at(90_000 - 600));
        $this->em->flush();

        return [$answered, $declined, $reviewed, $leftOpen, $keyed];
    }

    /**
     * A to-do and a question that suggest a session with a prompt, so the preview shows the field the owner edits.
     * The bridge that opens sessions stays live for years, because the field shows only while one is live.
     *
     * @return list<InboxItem>
     */
    private function seedSessionPromptItems(SeedContext $context, Project $project, User $owner, Card $card): array
    {
        $bridgeId = DevSeedId::of('bridge/bridge/session');
        if (!$this->bridges->findOneBy(['id' => $bridgeId]) instanceof Bridge) {
            $bridge = new Bridge($owner, $bridgeId, [(string) $project->id], self::CLI_VERSION, $context->now->modify('+10 years'));
            $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_SESSION];
            $this->em->persist($bridge);
        }

        $rebuild = $this->item($context, 'session-rebuild', $project, InboxItemKind::Todo, 'Rebuild the Design System artifact', false, 300, [], static function (InboxItem $item): void {
            $item->suggestedActions = [['action' => 'start-session', 'reason' => 'The rebuild needs a session on your machine.', 'recommended' => true, 'cardId' => null, 'command' => null, 'proposedEntry' => null, 'prompt' => 'Use the loupe-design-rebuild skill in this checkout. First check that the branch is main, and run git pull --ff-only.']];
        });
        $this->linkCard($rebuild, $card);
        $this->ask($context, 'session-rebuild', $project, [$rebuild], 300, 'The rebuild needs a session.', null);

        $checklist = $this->item($context, 'session-checklist', $project, InboxItemKind::Question, 'Which steps does the onboarding checklist keep?', false, 240, [
            'options' => ['All five', 'Only the first three'],
            'freeText' => true,
        ], static function (InboxItem $item): void {
            $item->suggestedActions = [['action' => 'start-session', 'reason' => 'Walk through the checklist together.', 'recommended' => true, 'cardId' => null, 'command' => null, 'proposedEntry' => null, 'prompt' => 'Read the onboarding checklist card, and go through each step with the owner.']];
        });
        $this->linkCard($checklist, $card);
        $this->ask($context, 'session-checklist', $project, [$checklist], 240, 'The checklist needs a choice.', null);
        $this->em->flush();

        return [$rebuild, $checklist];
    }

    /**
     * Two to-dos with a command run: one still running, one that succeeded. Each holds a stored output log.
     *
     * @return list<InboxItem>
     */
    private function seedCommandRuns(SeedContext $context, Project $project, User $owner, Card $card): array
    {
        $bridgeId = DevSeedId::of('bridge/bridge/design-export');
        $bridge = $this->bridges->findOneBy(['id' => $bridgeId]);
        if (!$bridge instanceof Bridge) {
            $bridge = new Bridge($owner, $bridgeId, [(string) $project->id], self::CLI_VERSION, $context->now);
            $bridge->capabilities = [Bridge::CAPABILITY_COMMANDS, Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_RUN_COMMAND];
            $bridge->lastSeenAt = $context->now;
            $bridge->commandEntries = [['name' => 'design-export', 'description' => null, 'params' => [['name' => 'out', 'pattern' => '[a-z/-]+', 'description' => null]], 'run' => ['bin/console', 'app:design-system:export', '{out}'], 'timeout' => '10m']];
            $bridge->worktrees = [['projectId' => (string) $project->id, 'branch' => 'main', 'path' => '/work/loupe']];
            $this->em->persist($bridge);
        }

        $items = [];
        foreach ([
            [WorkerRunState::Running, 'Export the design system for the rebuild', 12, 20],
            [WorkerRunState::Succeeded, 'Export the design system again', 40, 14],
        ] as $index => [$state, $title, $lines, $seconds]) {
            $slug = 'command-run-'.$index;
            $requestId = DevSeedId::of('bridge/work-request/'.$slug);

            if (!$this->em->find(WorkRequest::class, $requestId) instanceof WorkRequest) {
                $request = new WorkRequest(
                    project: $project,
                    subjectType: WorkSubject::CARD,
                    subjectId: $card->id ?? throw new \LogicException('A stored card has an id.'),
                    cardNumber: $card->number,
                    kind: 'design-export',
                    capability: Bridge::CAPABILITY_RUN_COMMAND,
                    ruleId: 'inbox:run-command',
                    createdAt: $context->at(60 - $index * 10),
                );
                $request->state = WorkerRunState::Running === $state ? WorkRequestState::Claimed : WorkRequestState::Done;
                $request->settledAt = WorkerRunState::Running === $state ? null : $context->now;
                $context->ids->assign($request, $requestId);
                $this->em->persist($request);
                $this->em->flush();
            }

            $item = $this->item($context, $slug, $project, InboxItemKind::Todo, $title, false, 600 - $index * 20, [], static function (InboxItem $item): void {
                $item->suggestedActions = [['action' => 'run-command', 'reason' => 'The canvas needs the new tokens.', 'recommended' => true, 'cardId' => null, 'command' => ['entry' => 'design-export', 'branch' => 'main', 'params' => ['out' => 'var/design-system']], 'proposedEntry' => null]];
            });
            $this->linkCard($item, $card);
            $this->ask($context, $slug, $project, [$item], 600 - $index * 20, 'The export needs a run on your machine.', $bridge->id);
            if ([] === $this->inboxActions->findByItem($item)) {
                $action = new InboxAction($item, InboxActionKind::RunCommand, $owner, '', $context->at(60 - $index * 10));
                $action->workRequestId = $requestId;
                $this->em->persist($action);
            }
            $items[] = $item;

            $runId = DevSeedId::of('bridge/run/'.$slug);
            if (!$this->em->find(WorkerRun::class, $runId) instanceof WorkerRun) {
                $startedAt = $context->at($seconds);
                $run = new WorkerRun(
                    project: $project,
                    bridgeId: $bridge->id,
                    subjectType: WorkSubject::CARD,
                    subjectId: $card->id ?? throw new \LogicException('A stored card has an id.'),
                    cardNumber: $card->number,
                    workKind: 'design-export',
                    state: $state,
                    runKey: DevSeedId::of('bridge/run-key/'.$slug),
                    startedAt: $startedAt,
                    endedAt: WorkerRunState::Running === $state ? null : $context->now,
                    exitCode: WorkerRunState::Running === $state ? null : 0,
                    kind: WorkerRunKind::Command,
                    workRequestId: $requestId,
                );
                $context->ids->assign($run, $runId);
                $this->em->persist($run);
                $this->em->persist(new WorkerRunStateChange($run, $state, $startedAt, $startedAt));

                $log = implode('', array_map(static fn (int $line): string => \sprintf("Exporting components %d/%d\n", $line, $lines), range(1, $lines)));
                $this->em->persist(new WorkerRunOutputChunk($run, 0, \strlen($log), $log));
            }
        }
        $this->em->flush();

        return $items;
    }

    /**
     * A to-do that suggests a shared command which this project replaces with its own entry, so Run is off.
     * It uses the bridge of the command runs, which a database from an older seed holds without the row.
     */
    private function seedReplacedCommand(SeedContext $context, Project $project, Card $card): InboxItem
    {
        $bridge = $this->bridges->findOneBy(['id' => DevSeedId::of('bridge/bridge/design-export')])
            ?? throw new \LogicException('The bridge of the command runs does not exist.');
        if (!array_any($bridge->commandEntries ?? [], static fn (array $row): bool => 'worktree-teardown' === $row['name'])) {
            $bridge->commandEntries = [...$bridge->commandEntries ?? [], ['name' => 'worktree-teardown', 'description' => null, 'params' => [], 'run' => ['just', 'worktree-down'], 'timeout' => '10m', 'projectId' => null, 'exceptProjects' => [(string) $project->id]]];
        }

        $item = $this->item($context, 'command-replaced', $project, InboxItemKind::Todo, 'Remove the worktree of the onboarding card', false, 270, [], static function (InboxItem $item): void {
            $item->suggestedActions = [['action' => 'run-command', 'reason' => 'The branch is merged.', 'recommended' => true, 'cardId' => null, 'command' => ['entry' => 'worktree-teardown', 'branch' => 'main', 'params' => []], 'proposedEntry' => "action: command\nrun: [just, worktree-down]"]];
        });
        $this->linkCard($item, $card);
        $this->ask($context, 'command-replaced', $project, [$item], 270, 'The cleanup needs a run on your machine.', $bridge->id);

        return $item;
    }

    /**
     * A waiting change of the repository entries on three bridges, one for each state of Confirm: on, off because
     * the bridge takes no confirmation, and off because Loupe holds only a part of the diff. Each bridge row and
     * notice hold what the reconciler would write, so the sweep leaves them as they are.
     *
     * @return list<InboxItem>
     */
    private function seedRepositoryEntryChanges(SeedContext $context, Project $project, User $owner): array
    {
        $confirms = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_ADD_ENTRY, Bridge::CAPABILITY_CONFIRM_ENTRIES];
        $diff = <<<'DIFF'
            .loupe/bridge.yaml on origin/main of git@github.com:acme/webshop.git, blob 7d1f0c9a52b84e6f9a3c2d18e5b0a47c6f29d3b1

            implement (changed)
              prompt: Implement card {cardNumber}.
              before:
            -   run: [bin/setup, '{cardNumber}']
            +   run: [bin/worktrees/worktree-setup.sh, '{cardNumber}']

            teardown (added)
            + action: command
            + run: [bin/worktrees/worktree-teardown.sh, '{cardNumber}']
            + before:
            +   run: [sh, -c, 'true{gap}; bin/worktrees/worktree-stop.sh --every-service-of-the-worktree-and-its-database']

            Summary for webshop:
              added: teardown
              changed: implement

            DIFF;
        // A long line with a long run of spaces, so the page shows that the block wraps it and hides no end of a command.
        $diff = str_replace('{gap}', str_repeat(' ', 200), $diff);

        $items = [];
        foreach ([
            ['entries-confirm', 'entries-studio', $confirms, $diff, false],
            ['entries-manual', 'entries-build-box', [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS], $diff, false],
            ['entries-cut', 'entries-old-laptop', $confirms, substr($diff, 0, (int) strpos($diff, 'teardown (added)')), true],
        ] as $index => [$slug, $name, $capabilities, $shown, $truncated]) {
            $bridgeId = DevSeedId::of('bridge/bridge/'.$slug);
            $row = [
                'projectId' => $project->requireId()->toRfc4122(),
                'state' => RepositoryEntryState::Pending->value,
                'branch' => 'main',
                'confirmedBlob' => '2a9e4b7c1d0f58e3a6b2c94d7e1f0a35c8b6d2e4',
                'pendingBlob' => '7d1f0c9a52b84e6f9a3c2d18e5b0a47c6f29d3b1',
                'diff' => $shown,
                'diffTruncated' => $truncated,
            ];
            $bridge = $this->bridges->findOneBy(['id' => $bridgeId]);
            if (!$bridge instanceof Bridge) {
                $bridge = new Bridge($owner, $bridgeId, [$row['projectId']], self::CLI_VERSION, $context->now);
                $bridge->name = $name;
                $bridge->requestedName = $name;
                $bridge->capabilities = $capabilities;
                $bridge->repositoryEntries = [$row];
                $this->em->persist($bridge);
            }

            $secondsAgo = 200 - $index * 10;
            $item = $this->item($context, $slug, $project, InboxItemKind::Notice, $this->entryChangeText->title($name), false, $secondsAgo, [
                'body' => $this->entryChangeText->body($project, $name, $row['branch'], $row['pendingBlob']),
            ], origin: InboxAskOrigin::Loupe);
            if (null === $this->inboxRepositoryEntryChanges->findOneForItem($item)) {
                $this->em->persist(new InboxRepositoryEntryChange($project, $item, $owner->id ?? throw new \LogicException('A stored user has an id.'), $bridgeId, $row['pendingBlob'], $context->at($secondsAgo), $row['branch'], $row['confirmedBlob'], $row['diff'], $row['diffTruncated']));
            }
            // The next item takes the next number, which it reads from the stored items.
            $this->em->flush();
            $items[] = $item;
        }

        return $items;
    }

    /**
     * A bridge whose account lost its login, the work of a card that waits for it, and the open alert, in the shape
     * AccountLoginReconciler stores. A reconcile after the bridge turns quiet keeps the alert open and drops the card.
     */
    private function seedLoginAlert(SeedContext $context, Project $project, User $owner, Card $card): InboxItem
    {
        $bridgeId = DevSeedId::of('bridge/bridge/login-expired');
        $name = 'review-box';
        $account = 'claude-worker';
        // A kind that no workflow rule asks for, so the account holds back no other dev work.
        $workKind = 'login-demo';
        $bridge = $this->bridges->findOneBy(['id' => $bridgeId]);
        if (!$bridge instanceof Bridge) {
            $bridge = new Bridge($owner, $bridgeId, [$project->requireId()->toRfc4122()], self::CLI_VERSION, $context->now);
            $bridge->name = $name;
            $bridge->requestedName = $name;
            $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
            $this->em->persist($bridge);
        }
        $bridge->accounts = [['name' => $account, 'harness' => 'claude-code', 'state' => 'failing', 'reason' => 'login expired', 'used' => true, 'kinds' => [$workKind], 'cause' => Bridge::ACCOUNT_CAUSE_LOGIN]];
        $bridge->accountsReportedAt = $context->now;
        $bridge->lastSeenAt = $context->now;

        $requestId = DevSeedId::of('bridge/work-request/login-expired');
        if (!$this->em->find(WorkRequest::class, $requestId) instanceof WorkRequest) {
            $request = new WorkRequest(
                project: $project,
                subjectType: WorkSubject::CARD,
                subjectId: $card->id ?? throw new \LogicException('A stored card has an id.'),
                cardNumber: $card->number,
                kind: $workKind,
                capability: null,
                ruleId: 'inbox:send-agent',
                createdAt: $context->at(240),
            );
            $context->ids->assign($request, $requestId);
            $this->em->persist($request);
        }

        $item = $this->item($context, 'account-login', $project, InboxItemKind::Wait, $this->accountLoginText->title($account, $name, 1), true, 150, [
            'body' => $this->accountLoginText->body($account, $name, [$card]),
        ], origin: InboxAskOrigin::Loupe, accountLogin: true);
        $this->linkCard($item, $card);

        $askId = DevSeedId::of('inbox/ask/account-login');
        $ask = $this->em->find(InboxAsk::class, $askId);
        if (!$ask instanceof InboxAsk) {
            $ask = new InboxAsk(project: $project, sessionId: null, bridgeId: null, createdAt: $context->at(150));
            $ask->closedAt = $item->closedAt;
            $context->ids->assign($ask, $askId);
            $this->em->persist($ask);
        }
        if (!$ask->items->exists(static fn (int $key, InboxAskItem $link): bool => $link->item === $item)) {
            $ask->items->add(new InboxAskItem($ask, $item));
        }

        if (!$this->inboxAccountLogins->findOneBy(['item' => $item]) instanceof InboxAccountLogin) {
            $episode = new InboxAccountLogin($project, $item, $bridgeId, $account, $context->at(150));
            $episode->endedAt = $item->closedAt;
            $this->em->persist($episode);
        }

        return $item;
    }

    /**
     * A second account of the bridge of the login alert, whose login expires in two days, and its open notice, in
     * the shape AccountLoginExpiryReconciler stores. Each run moves the date, so an open notice follows it.
     */
    private function seedLoginExpiryNotice(SeedContext $context, Project $project): InboxItem
    {
        $bridge = $this->bridges->findOneBy(['id' => DevSeedId::of('bridge/bridge/login-expired')])
            ?? throw new \LogicException('The login alert stores its bridge first.');
        $account = 'claude-night';
        $expiresAt = $context->now->setTimezone(new \DateTimeZone('UTC'))->modify('+2 days');
        $bridge->accounts = [...($bridge->accounts ?? []), ['name' => $account, 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null, 'used' => true, 'kinds' => [], 'loginExpiresAt' => $expiresAt->format(\DATE_ATOM)]];

        $title = $this->accountLoginExpiryText->title($account, $bridge->label, $expiresAt, $context->now);
        $body = $this->accountLoginExpiryText->body($account, $bridge->label, $expiresAt, $context->now);
        $item = $this->item($context, 'account-login-expiry', $project, InboxItemKind::Notice, $title, false, 100, ['body' => $body], origin: InboxAskOrigin::Loupe);
        if (InboxItemState::Open === $item->state) {
            $item->title = $title;
            $item->body = $body;
        }

        if (!$this->inboxAccountLoginExpiries->findOneBy(['item' => $item]) instanceof InboxAccountLoginExpiry) {
            $episode = new InboxAccountLoginExpiry($project, $item, $bridge->id, $account, $context->at(100));
            $episode->endedAt = $item->closedAt;
            $this->em->persist($episode);
        }

        return $item;
    }

    /**
     * A notice that a CI job made with an API key, and its twin that Loupe made with no key.
     * Each ask has no session and closed at once, as the API makes it.
     *
     * @return list<InboxItem>
     */
    private function seedApiKeyNotices(SeedContext $context, Project $project): array
    {
        return [
            $this->closedNotice($context, $project, 'api-key-notice', 5_400, InboxAskOrigin::ApiKey, static function (InboxItem $item): void {
                $item->apiKeyId = DevSeedId::of('inbox/api-key/weekly-ci');
                $item->apiKeyName = 'Weekly CI';
                $item->dedupeKey = 'weekly-mutation';
            }),
            $this->closedNotice($context, $project, 'api-key-notice-twin', 5_460, InboxAskOrigin::Loupe),
        ];
    }

    /**
     * An ended outage in the shape BridgeOutageReconciler stores, with no ask. It names the two accounts of the main
     * bridge that fail for the project. It is closed, because the reconciler rewrites or closes an open notice.
     *
     * @param list<Card> $cards
     */
    private function seedBridgeOutageNotice(SeedContext $context, Project $project, array $cards): InboxItem
    {
        usort($cards, static fn (Card $a, Card $b): int => $a->number <=> $b->number);
        $cardLines = array_map(
            fn (Card $card): string => '- '.$this->translator->trans('inbox.bridge_outage.body.card', ['%number%' => $card->number, '%title%' => MarkdownLiteral::line($card->title)], null, $this->locale),
            $cards,
        );
        $failingLines = [];
        foreach ([
            ['inbox.bridge_outage.body.failing_account_temporary', DevBridgeSeeder::TIMED_OUT_ACCOUNT, DevBridgeSeeder::TIMED_OUT_REASON],
            ['inbox.bridge_outage.body.failing_account', DevBridgeSeeder::FAULT_ACCOUNT, DevBridgeSeeder::FAULT_REASON],
        ] as [$key, $account, $reason]) {
            $failingLines[] = '* '.$this->translator->trans($key, ['%account%' => $account, '%bridge%' => MarkdownLiteral::line(Bridge::labelFor(DevBridgeSeeder::MAIN_BRIDGE, null)), '%reason%' => MarkdownLiteral::line($reason)], null, $this->locale);
        }
        $body = $this->translator->trans('inbox.bridge_outage.body.intro_online', [], null, $this->locale)."\n\n".implode("\n", $cardLines)."\n\n".implode("\n", $failingLines);
        $closedAt = $context->at(4_500 - 1_800);

        $notice = $this->item($context, 'bridge-outage', $project, InboxItemKind::Notice, $this->translator->trans('inbox.bridge_outage.title', [], null, $this->locale), false, 4_500, [], static function (InboxItem $item) use ($closedAt): void {
            $item->state = InboxItemState::Resolved;
            $item->closedBy = InboxCloser::Loupe;
            $item->closeCause = InboxCloseCause::FactEnded;
            $item->closedAt = $closedAt;
            $item->updatedAt = $closedAt;
        }, InboxAskOrigin::Loupe);
        // Written on each seed, so a notice from an older seed names the same accounts as the bridge row.
        $notice->body = $body;
        foreach ($cards as $card) {
            $this->linkCard($notice, $card);
        }

        if (!$this->inboxBridgeOutages->findOneBy(['item' => $notice]) instanceof InboxBridgeOutage) {
            $outage = new InboxBridgeOutage($project, $notice, $context->at(4_500 + 600));
            $outage->endedAt = $notice->closedAt;
            $this->em->persist($outage);
        }

        return $notice;
    }

    /** @param (\Closure(InboxItem): void)|null $adjust */
    private function closedNotice(SeedContext $context, Project $project, string $slug, int $secondsAgo, InboxAskOrigin $origin, ?\Closure $adjust = null): InboxItem
    {
        $notice = $this->item($context, $slug, $project, InboxItemKind::Notice, 'The weekly mutation run failed', false, $secondsAgo, [
            'body' => 'The weekly CI run of `just mutation` ended with a failure. Read the run log before the next release.',
        ], $adjust, $origin);

        $id = DevSeedId::of('inbox/ask/'.$slug);
        $ask = $this->em->find(InboxAsk::class, $id);
        if (!$ask instanceof InboxAsk) {
            $ask = new InboxAsk(project: $project, sessionId: null, bridgeId: null, createdAt: $context->at($secondsAgo));
            $ask->closedAt = $context->at($secondsAgo);
            $context->ids->assign($ask, $id);
            $this->em->persist($ask);
        }
        if (!$ask->items->exists(static fn (int $key, InboxAskItem $link): bool => $link->item === $notice)) {
            $ask->items->add(new InboxAskItem($ask, $notice));
        }

        return $notice;
    }

    /**
     * Finds the item by its fixed id, or stores a new one.
     *
     * @param array{body?: string, options?: list<string>, freeText?: bool} $fields
     * @param (\Closure(InboxItem): void)|null                              $adjust runs only on a new item
     */
    private function item(SeedContext $context, string $slug, Project $project, InboxItemKind $kind, string $title, bool $blocking, int $secondsAgo, array $fields, ?\Closure $adjust = null, InboxAskOrigin $origin = InboxAskOrigin::Agent, bool $accountLogin = false): InboxItem
    {
        $id = DevSeedId::of('inbox/item/'.$slug);
        $existing = $this->em->find(InboxItem::class, $id);
        if ($existing instanceof InboxItem) {
            return $existing;
        }

        $item = new InboxItem(
            project: $project,
            number: $this->inboxItems->nextNumber($project),
            kind: $kind,
            title: $title,
            blocking: $blocking,
            origin: $origin,
            body: $fields['body'] ?? null,
            options: $fields['options'] ?? [],
            freeText: $fields['freeText'] ?? false,
            createdAt: $context->at($secondsAgo),
            accountLogin: $accountLogin,
        );
        if (null !== $adjust) {
            $adjust($item);
        }
        $context->ids->assign($item, $id);
        $this->em->persist($item);
        // The next number reads the stored items, so each item is stored before the next one asks.
        $this->em->flush();

        return $item;
    }

    private function linkCard(InboxItem $item, Card $card): void
    {
        if (!$item->cards->exists(static fn (int $key, InboxItemCard $link): bool => $link->card === $card)) {
            $item->cards->add(new InboxItemCard($item, $card));
        }
    }

    private function linkDocumentToItem(InboxItem $item, Document $document): void
    {
        if (!$item->documents->exists(static fn (int $key, InboxItemDocument $link): bool => $link->document === $document)) {
            $item->documents->add(new InboxItemDocument($item, $document));
        }
    }

    /**
     * A deleted target leaves the review with a null key, so a restored target goes back on it.
     *
     * @param (\Closure(InboxReview): void)|null $adjust runs only on a new review
     */
    private function review(InboxItem $item, Document|CardPullRequest $target, ?\Closure $adjust = null): void
    {
        $review = $this->inboxReviews->findOneBy(['item' => $item]);
        if ($review instanceof InboxReview) {
            if ($target instanceof Document) {
                $review->document ??= $target;
            } else {
                $review->pullRequest ??= $target;
            }

            return;
        }

        $review = new InboxReview($item, $target);
        if (null !== $adjust) {
            $adjust($review);
        }
        $this->em->persist($review);
    }

    /**
     * Finds the ask by its fixed id, or stores a new one, and joins each item that it does not hold yet.
     *
     * @param list<InboxItem> $items
     */
    private function ask(SeedContext $context, string $slug, Project $project, array $items, int $secondsAgo, string $text, ?Uuid $bridgeId, ?\DateTimeImmutable $closedAt = null): void
    {
        $id = DevSeedId::of('inbox/ask/'.$slug);
        $ask = $this->em->find(InboxAsk::class, $id);
        if (!$ask instanceof InboxAsk) {
            $ask = new InboxAsk(
                project: $project,
                sessionId: DevSeedId::of('inbox/session/'.$slug),
                bridgeId: $bridgeId,
                context: $text,
                createdAt: $context->at($secondsAgo),
            );
            $ask->closedAt = $closedAt;
            $context->ids->assign($ask, $id);
            $this->em->persist($ask);
        }

        foreach ($items as $item) {
            if (!$ask->items->exists(static fn (int $key, InboxAskItem $link): bool => $link->item === $item)) {
                $ask->items->add(new InboxAskItem($ask, $item));
            }
        }
    }
}
