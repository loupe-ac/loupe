<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\Controller;

use App\Mercure\ProjectTopicBuilder;
use App\Module\Account\Entity\User;
use App\Module\Project\Entity\Project;
use App\Module\Workflow\Command\BindWorkflowTemplateCommand;
use App\Module\Workflow\Entity\WorkflowBinding;
use App\Module\Workflow\Template\AppRules;
use App\Module\Workflow\Template\ShippedTemplates;
use App\Module\Workflow\Template\TemplateParser;
use App\Tests\Module\Workflow\DocumentRules\TestDocumentRules;
use App\Tests\Module\Workflow\Template\AppRulesTest;
use App\Tests\Module\Workflow\Template\TemplateParserTest;
use App\Tests\Module\Workflow\WorkflowProjects;
use App\Tests\Support\AcceptedTerms;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

final class ShowWorkflowSettingsControllerTest extends WebTestCase
{
    use WorkflowProjects;

    private KernelBrowser $client;

    private ?string $rulesDirectory = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->rulesDirectory) {
            TestDocumentRules::remove($this->rulesDirectory);
            $this->rulesDirectory = null;
        }
        parent::tearDown();
    }

    public function test_a_lifecycle_project_shows_its_template_slots_and_rules(): void
    {
        $project = $this->workflowProject('workflow-page-lifecycle');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-workflow-template]', 'Lifecycle');
        self::assertSelectorTextContains('[data-workflow-timings] [data-workflow-no-timeout]', 'no time limit');
        self::assertSelectorTextNotContains('[data-workflow-timings]', 'Work timeout');
        self::assertSame(['next', 'product-design', 'tech-design', 'implementation', 'in-review'], $crawler->filter('[data-slot-key]')->extract(['data-slot-key']));
        self::assertSelectorTextContains('[data-slot-key="tech-design"]', 'Tech design');
        self::assertSelectorTextContains('[data-slot-key="implementation"] [data-slot-column]', 'In progress');
        self::assertSelectorTextContains('[data-rule-id="product-design-approved"]', 'Move the card to Tech design');
        self::assertSelectorTextContains('[data-rule-id="implement"]', 'implement');
        self::assertCount(1, $crawler->filter('#rule-implement[data-rule-id="implement"]'));
        self::assertCount(1, $crawler->filter('[data-workflow-app-rules] #rule-post-widget-review[data-rule-id="post-widget-review"]'));
        self::assertSame(
            ['Stop the work of the card', 'Request changes on the documents', 'Move the card to Product design'],
            array_map(trim(...), $crawler->filter('[data-rule-id="product-design-undo"] [data-rule-action]')->extract(['_text'])),
        );
        self::assertCount(1, $crawler->filter('[data-rule-id="implement"] [data-rule-action]'));
        self::assertSelectorTextContains('[data-rule-id="implement"] [data-condition-source="workflow.source.board"]', 'Board: not card.type (types: ["epic"])');
        self::assertSelectorTextContains('[data-rule-id="implement"] [data-condition-source="workflow.source.forge"]', 'Forge: not card.pr.linked');
        self::assertSelectorTextContains('[data-rule-id="merged"] [data-condition-source="workflow.source.board"]', 'Board: not card.in_slot (slot: @terminal), card.children.finished');
        self::assertSelectorNotExists('[data-rule-missing]');
        self::assertSelectorTextContains('[data-workflow-app-rules] [data-rule-id="post-widget-review"] [data-condition-source="workflow.source.board"]', 'Board: card.site_review.verdict_unsent');
        self::assertSelectorNotExists('[data-workflow-template-rules] [data-rule-id="post-widget-review"]');
        // A discovery run asks for its own work, so no rule of the workflow names it.
        self::assertSelectorNotExists('[data-rule-id="discovery"]');
        self::assertSelectorExists('[data-manual-move]');
        self::assertSame(['Anyone', 'A session that opens its run with the move'], array_values(array_unique($crawler->filter('[data-manual-move-by]')->extract(['_text']))));
        self::assertSame(['feature', 'bug', 'security', 'tooling', 'docs', 'idea', 'epic'], $crawler->filter('[data-workflow-types] [data-card-type]')->extract(['data-card-type']));
        self::assertSelectorTextContains('[data-workflow-types] [data-card-type="feature"]', 'Feature');
        self::assertSelectorTextContains('[data-workflow-types] [data-card-type="feature"]', 'Default');
        self::assertSelectorTextNotContains('[data-workflow-types] [data-card-type="bug"]', 'Default');
        self::assertSelectorExists('[data-workflow-types] [data-card-type="bug"] .lp-tag--amber');
        self::assertSelectorTextSame('[data-workflow-types] [data-card-type="bug"] [data-card-type-capabilities]', 'None');
        self::assertSelectorTextSame('[data-workflow-types] [data-card-type="epic"] [data-card-type-capabilities]', 'Can have children, Gets a lane');
        self::assertSelectorTextContains('[data-workflow-timings]', '10, 60, 360');
        self::assertSelectorTextContains('[data-workflow-timings]', '360');
        self::assertSelectorTextNotContains('[data-workflow-timings]', 'timeout');
        self::assertSelectorTextContains('[data-workflow-timings]', 'Retries after failed work: 2, 3, 5 minutes');
        self::assertCount(1, $crawler->filter('main [data-workflow-template]'));
        self::assertCount(0, $crawler->filter('main form, main button:not(.lp-overflow-cue__arrow)'));
        self::assertSelectorExists('a.lp-sidebar__link--active[href="/projects/'.$project->id.'/workflow"]');
    }

    public function test_the_page_is_a_live_frame_that_follows_column_changes(): void
    {
        $project = $this->workflowProject('workflow-page-live');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        $region = $crawler->filter('turbo-frame#workflow-live[data-controller="live-region"]');
        self::assertCount(1, $region);
        self::assertSame('["board.columns_changed"]', $region->attr('data-live-region-types-value'));
        self::assertSame('/projects/'.$project->id.'/workflow/frame', $region->attr('data-live-region-url-value'));
        self::assertCount(1, $region->filter('[data-workflow-template]'));
        $topics = self::getContainer()->get(ProjectTopicBuilder::class);
        self::assertInstanceOf(ProjectTopicBuilder::class, $topics);
        self::assertContains(
            $topics->forBoard($project->id ?? throw new \LogicException('Project has no id.')),
            $crawler->filter('form#mercure-subscriptions input[data-mercure-topic]')->each(static fn (Crawler $input): ?string => $input->attr('value')),
        );
    }

    public function test_the_frame_route_answers_the_frame_alone(): void
    {
        $project = $this->workflowProject('workflow-frame-route');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow/frame');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#workflow-live'));
        self::assertCount(1, $crawler->filter('[data-workflow-template]'));
        self::assertCount(0, $crawler->filter('form#mercure-subscriptions'));
    }

    public function test_the_frame_route_refuses_a_stranger(): void
    {
        $project = $this->workflowProject('workflow-frame-stranger');
        $this->bindLifecycle($project);
        $stranger = $this->stampedOwner($this->workflowProject('workflow-frame-other'));

        $this->client->loginUser($stranger);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow/frame');

        self::assertResponseStatusCodeSame(403);
    }

    public function test_a_deleted_column_reads_as_not_linked(): void
    {
        $project = $this->workflowProject('workflow-page-deleted');
        $this->bindLifecycle($project);
        $this->em()->remove($this->column($project, 'tech-design'));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-slot-key="tech-design"] [data-slot-column]', 'Not linked');
    }

    public function test_the_markers_of_the_template_are_listed_in_order(): void
    {
        $project = $this->workflowProject('workflow-page-markers');
        $this->em()->persist(new WorkflowBinding($project, 'markers-test', '1', Yaml::parseFile(TemplateParserTest::MARKERS_FIXTURE)));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSame(['has-pull-request', 'blocked', 'quiet', 'held'], $crawler->filter('[data-workflow-markers] [data-marker-key]')->extract(['data-marker-key']));
        self::assertSelectorTextContains('[data-marker-key="has-pull-request"] [data-marker-kind]', 'Waiting');
        self::assertSelectorTextContains('[data-marker-key="has-pull-request"] [data-marker-slots]', 'workflow.slot.build, workflow.slot.review');
        self::assertSelectorTextContains('[data-marker-key="blocked"] [data-marker-slots]', 'every column that is not terminal');
        self::assertSelectorTextContains('[data-marker-key="has-pull-request"] [data-condition-source="workflow.source.forge"]', 'Forge: pr.open');
        self::assertSelectorTextContains('[data-marker-key="quiet"] [data-marker-fallback]', 'Fallback');
        self::assertSelectorNotExists('[data-marker-key="blocked"] [data-marker-fallback]');
        self::assertSelectorNotExists('[data-marker-missing]');
        self::assertSame('Markers', $crawler->filter('[data-workflow-markers] .lp-data-table[role="table"]')->attr('aria-label'));
        $crawler->filter('[data-workflow-markers] [data-marker-key]')->each(static function (Crawler $row): void {
            self::assertSame('row', $row->attr('role'));
            self::assertSame(['cell', 'cell', 'cell', 'cell'], $row->children()->extract(['role']));
        });
    }

    public function test_a_template_without_markers_says_so(): void
    {
        $project = $this->workflowProject('workflow-page-no-markers');
        $shipped = static::getContainer()->get(ShippedTemplates::class);
        self::assertInstanceOf(ShippedTemplates::class, $shipped);
        $source = $shipped->source('simple');
        unset($source['markers'], $source['inbox']);
        $this->em()->persist(new WorkflowBinding($project, 'simple', '2', $source));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-workflow-markers]', 'This template declares no markers.');
        self::assertSelectorNotExists('[data-marker-key]');
    }

    public function test_the_metrics_of_the_template_are_listed_in_order(): void
    {
        $project = $this->workflowProject('workflow-page-metrics');
        $shipped = static::getContainer()->get(ShippedTemplates::class);
        self::assertInstanceOf(ShippedTemplates::class, $shipped);
        $source = $shipped->source('simple');
        $source['metrics'] = [
            ['key' => 'conflicts', 'label' => 'Conflicts', 'description' => 'The conflicts of a card.', 'count' => ['reason' => 'conflict'], 'splitBy' => 'reason'],
            ['key' => 'delivery-rate', 'label' => 'Delivery rate', 'description' => 'The share that merged.', 'rate' => ['outcome' => 'merged']],
        ];
        $this->em()->persist(new WorkflowBinding($project, 'simple', '2', $source));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSame(['conflicts', 'delivery-rate'], $crawler->filter('[data-workflow-metrics] [data-metric-key]')->extract(['data-metric-key']));
        self::assertSelectorTextContains('[data-metric-key="conflicts"] [data-metric-label]', 'Conflicts');
        self::assertSelectorTextContains('[data-metric-key="conflicts"] [data-metric-description]', 'The conflicts of a card.');
        self::assertSelectorTextContains('[data-metric-key="conflicts"] [data-metric-id]', 'conflicts');
        self::assertSelectorTextContains('[data-metric-key="conflicts"] [data-metric-type]', 'Count');
        self::assertSelectorTextContains('[data-metric-key="delivery-rate"] [data-metric-type]', 'Rate');
        self::assertSelectorTextContains('[data-metric-key="delivery-rate"] [data-metric-reads]', 'Finished cards that a move with outcome merged ended');
        self::assertSame('Metrics', $crawler->filter('[data-workflow-metrics] .lp-data-table[role="table"]')->attr('aria-label'));
        $crawler->filter('[data-workflow-metrics] [data-metric-key]')->each(static function (Crawler $row): void {
            self::assertSame('row', $row->attr('role'));
            self::assertSame(['cell', 'cell', 'cell', 'cell'], $row->children()->extract(['role']));
        });
    }

    public function test_a_template_without_metrics_says_so(): void
    {
        $project = $this->workflowProject('workflow-page-no-metrics');
        $shipped = static::getContainer()->get(ShippedTemplates::class);
        self::assertInstanceOf(ShippedTemplates::class, $shipped);
        $source = $shipped->source('simple');
        unset($source['metrics']);
        $this->em()->persist(new WorkflowBinding($project, 'simple', '2', $source));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-workflow-metrics]', 'This template declares no metrics.');
        self::assertSelectorNotExists('[data-metric-key]');
    }

    public function test_a_rule_whose_condition_no_longer_exists_is_marked(): void
    {
        $project = $this->workflowProject('workflow-page-missing');
        $this->em()->persist(new WorkflowBinding($project, 'test', '1', [
            'key' => 'test',
            'version' => 1,
            'defaultType' => 'feature',
            'types' => [
                ['key' => 'feature', 'label' => 'board.card.type.feature', 'tone' => 'lime'],
                ['key' => 'bug', 'label' => 'board.card.type.bug', 'tone' => 'amber'],
                ['key' => 'security', 'label' => 'board.card.type.security', 'tone' => 'red'],
                ['key' => 'tooling', 'label' => 'board.card.type.tooling', 'tone' => 'neutral'],
                ['key' => 'docs', 'label' => 'board.card.type.docs', 'tone' => 'green'],
                ['key' => 'idea', 'label' => 'board.card.type.idea', 'tone' => 'purple'],
                ['key' => 'epic', 'label' => 'board.card.type.epic', 'tone' => 'blue', 'capabilities' => ['children', 'lane']],
            ],
            'slots' => [],
            'manualMoves' => [],
            'backoffMinutes' => [10],
            'rules' => [
                ['id' => 'gone', 'when' => ['all' => [['card.gone' => []], ['card.parent.exists' => []]]], 'then' => ['request' => ['kind' => 'gone']]],
                ['id' => 'later', 'when' => ['card.parent.exists' => []], 'then' => ['jump' => []]],
                ['id' => 'hold', 'when' => ['card.parent.exists' => []], 'then' => ['pause' => ['reason' => 'held', 'until' => ['all' => [['card.parent.exists' => []], ['pr.open' => []]]]]]],
            ],
        ]));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-rule-id="gone"][data-rule-missing] .lp-tag', 'Condition no longer exists: card.gone');
        self::assertSelectorTextContains('[data-rule-id="later"][data-rule-missing] .lp-tag', 'Action not known to this version: jump');
        self::assertSelectorTextContains('[data-rule-id="gone"] [data-condition-source="workflow.source.board"]', 'Board: card.parent.exists');
        self::assertSelectorNotExists('[data-rule-id="gone"] [data-rule-until]');
        self::assertSelectorTextContains('[data-rule-id="hold"] [data-rule-until]', 'Until:');
        self::assertSelectorTextContains('[data-rule-id="hold"] [data-rule-until] [data-condition-source="workflow.source.board"]', 'Board: card.parent.exists');
        self::assertSelectorTextContains('[data-rule-id="hold"] [data-rule-until] [data-condition-source="workflow.source.forge"]', 'Forge: pr.open');
        self::assertCount(2, $crawler->filter('[data-rule-id="hold"] [data-condition-source="workflow.source.board"]'));
    }

    public function test_the_rules_the_app_adds_show_in_their_own_group(): void
    {
        $parser = self::getContainer()->get(TemplateParser::class);
        self::assertInstanceOf(TemplateParser::class, $parser);
        self::getContainer()->set(AppRules::class, new AppRules($parser, AppRulesTest::FIXTURE));
        $project = $this->workflowProject('workflow-page-app-rules');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-workflow-app-rules] h2', 'Rules the app adds');
        self::assertSelectorTextContains('[data-workflow-app-rules] [data-rule-id="app-groom"]', 'Backlog');
        self::assertSelectorTextContains('[data-workflow-app-rules] [data-rule-id="app-groom"]', 'groom');
        self::assertSelectorExists('[data-workflow-app-rules] [data-rule-id="app-tidy"]');
        self::assertSelectorNotExists('[data-workflow-app-rules] [data-rule-id="implement"]');
        self::assertSelectorNotExists('[data-workflow-template-rules] [data-rule-id="app-groom"]');
        self::assertSelectorExists('[data-workflow-template-rules] [data-rule-id="implement"]');
    }

    public function test_the_document_rules_show_in_a_section_after_the_rules_the_app_adds(): void
    {
        $this->useDocumentRules([['id' => 'app-write', 'when' => ['all' => []], 'then' => ['forge-write' => ['write' => 'post-review']]]]);
        $project = $this->workflowProject('workflow-page-document-rules');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-workflow-document-rules] h2', 'Document rules');
        self::assertSelectorTextContains('[data-workflow-document-rules]', 'Each of these rules acts on one document, not on a card.');
        $row = '[data-workflow-document-rules] #rule-'.TestDocumentRules::RULE_ID;
        self::assertSelectorTextContains($row, 'a document');
        self::assertSelectorTextContains($row.' [data-rule-action]', 'Request work: '.TestDocumentRules::KIND);
        self::assertSelectorTextContains($row.' [data-condition-source="workflow.source.board"]', 'Board: test.document.changes_requested, not test.document.covered, test.document.bridge_registered');
        self::assertCount(1, $crawler->filter('[data-rule-id="'.TestDocumentRules::RULE_ID.'"]'));
        self::assertCount(1, $crawler->filter('[data-workflow-app-rules] + [data-workflow-document-rules]'));
    }

    public function test_an_unbound_project_still_lists_the_document_rules(): void
    {
        $this->useDocumentRules();
        $project = $this->workflowProject('workflow-page-document-rules-unbound');
        $owner = $this->stampedOwner($project);
        $this->client->loginUser($owner);

        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-workflow-unbound]');
        self::assertSelectorExists('[data-workflow-document-rules] [data-rule-id="'.TestDocumentRules::RULE_ID.'"]');
    }

    public function test_the_frame_route_lists_the_document_rules(): void
    {
        $this->useDocumentRules();
        $project = $this->workflowProject('workflow-frame-document-rules');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);
        $this->client->loginUser($owner);

        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow/frame');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#workflow-live [data-workflow-document-rules] [data-rule-id="'.TestDocumentRules::RULE_ID.'"]');
    }

    public function test_an_app_with_no_document_rule_shows_no_section_for_them(): void
    {
        $parser = self::getContainer()->get(TemplateParser::class);
        self::assertInstanceOf(TemplateParser::class, $parser);
        self::getContainer()->set(AppRules::class, new AppRules($parser, AppRulesTest::FIXTURE));
        $project = $this->workflowProject('workflow-page-no-document-rules');
        $this->bindLifecycle($project);
        $owner = $this->stampedOwner($project);
        $this->client->loginUser($owner);

        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-workflow-app-rules]');
        self::assertSelectorNotExists('[data-workflow-document-rules]');
    }

    public function test_an_unbound_project_says_it_runs_no_template(): void
    {
        $project = $this->workflowProject('workflow-page-unbound');
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-workflow-unbound]', 'This project runs no workflow template yet.');
        self::assertSelectorNotExists('[data-slot-key]');
    }

    public function test_a_user_outside_the_project_is_refused(): void
    {
        $project = $this->workflowProject('workflow-page-stranger');
        $this->bindLifecycle($project);
        $stranger = new User(fullName: 'Stranger', email: 'workflow-stranger-'.uniqid().'@example.com', password: 'x');
        $stranger->emailVerifiedAt = new \DateTimeImmutable();
        AcceptedTerms::stamp($stranger, self::getContainer());
        $this->em()->persist($stranger);
        $this->em()->flush();
        $this->em()->clear();

        $this->client->loginUser($stranger);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseStatusCodeSame(403);
    }

    public function test_a_rule_names_the_column_flags_without_a_column_label(): void
    {
        $project = $this->workflowProject('workflow-page-simple');
        $this->bindHandler()(new BindWorkflowTemplateCommand($project, 'simple', []));
        $owner = $this->stampedOwner($project);

        $this->client->loginUser($owner);
        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/workflow');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-rule-id="merged"]', 'Move the card to a terminal column');
    }

    public function test_the_sidebar_links_the_page(): void
    {
        $project = $this->workflowProject('workflow-page-sidebar');
        $owner = $this->stampedOwner($project);
        $this->client->loginUser($owner);
        $link = 'a.lp-sidebar__link[href="/projects/'.$project->id.'/workflow"]';

        $this->client->request(Request::METHOD_GET, '/projects/'.$project->id.'/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains($link, 'Workflow');
    }

    /** @param list<array<string, mixed>> $cardRules */
    private function useDocumentRules(array $cardRules = []): void
    {
        $this->rulesDirectory = TestDocumentRules::directory($cardRules);
        self::getContainer()->set(AppRules::class, TestDocumentRules::appRules(self::getContainer(), $this->rulesDirectory));
    }

    private function stampedOwner(Project $project): User
    {
        $owner = $project->owner;
        $owner->emailVerifiedAt = new \DateTimeImmutable();
        AcceptedTerms::stamp($owner, self::getContainer());
        $this->em()->flush();
        $this->em()->clear();

        return $owner;
    }
}
