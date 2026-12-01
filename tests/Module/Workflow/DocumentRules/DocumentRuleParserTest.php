<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Board\Workflow\Condition\CardDocumentChangesRequested;
use App\Module\Bridge\Metric\BuiltInMetricKeys;
use App\Module\Workflow\Action\Actions;
use App\Module\Workflow\Action\PauseCard;
use App\Module\Workflow\Condition\CardInSlot;
use App\Module\Workflow\Condition\Conditions;
use App\Module\Workflow\Expression\AllOf;
use App\Module\Workflow\Expression\AnyOf;
use App\Module\Workflow\Expression\ConditionLeaf;
use App\Module\Workflow\Expression\Not;
use App\Module\Workflow\Template\ActionCall;
use App\Module\Workflow\Template\InvalidTemplate;
use App\Module\Workflow\Template\Rule;
use App\Module\Workflow\Template\Template;
use App\Module\Workflow\Template\TemplateMetricParser;
use App\Module\Workflow\Template\TemplateParser;
use App\Module\Workflow\Template\TemplatePrompts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentRuleParserTest extends TestCase
{
    public function test_a_document_rule_parses(): void
    {
        $rules = self::parser()->parseAppDocumentRules(['documentRules' => [TestDocumentRules::rule()]]);

        self::assertCount(1, $rules);
        self::assertSame(TestDocumentRules::RULE_ID, $rules[0]->id);
        self::assertSame(TestDocumentRules::KIND, $rules[0]->kind);
        self::assertSame('test-revise', $rules[0]->prompt);
        self::assertSame(['The skill is installed'], $rules[0]->checks);
        self::assertSame(['failed', 'timeout'], $rules[0]->retryOn);
        self::assertSame([2, 3], $rules[0]->backoffMinutes);
    }

    public function test_the_list_is_optional_and_the_app_rules_accept_the_key(): void
    {
        self::assertSame([], self::parser()->parseAppDocumentRules([]));
        self::assertSame([], self::parser()->parseAppRules(['rules' => [], 'documentRules' => []]));
    }

    public function test_a_card_condition_in_a_document_rule_fails(): void
    {
        $rule = ['when' => ['not' => ['card.in_slot' => ['slot' => '@backlog']]]] + TestDocumentRules::rule();

        self::assertErrors(['a document rule takes document conditions only'], static fn () => self::parser()->parseAppDocumentRules(['documentRules' => [$rule]]));
    }

    public function test_a_document_condition_in_a_card_rule_fails(): void
    {
        $rule = ['id' => 'r', 'when' => ['test.document.changes_requested' => []], 'then' => ['pause' => ['reason' => 'x']]];

        self::assertErrors(['only a document rule takes this condition'], static fn () => self::parser()->parseAppRules(['rules' => [$rule]]));
    }

    public function test_revises_document_tags_names_the_request_rules_that_require_the_tag(): void
    {
        $changes = new ConditionLeaf(new CardDocumentChangesRequested(), ['tag' => 'tech-design']);
        $request = new ActionCall('request', ['kind' => 'revise']);
        $pause = new ActionCall('pause', ['reason' => 'x']);
        $template = new Template('t', '1', [], [
            new Rule('revise', 'design', new AllOf([$changes]), [$request]),
            new Rule('recheck', 'design', new AllOf([new Not($changes)]), [$request]),
            new Rule('either', 'design', new AnyOf([$changes]), [$request]),
            new Rule('stop', 'design', $changes, [$pause]),
            new Rule('elsewhere', 'build', $changes, [$request]),
        ], [], [], [], 'feature');

        self::assertSame(['revise' => ['tech-design']], $template->revisesDocumentTags('design'));
        self::assertSame([], $template->revisesDocumentTags('review'));
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('invalidRules')]
    public function test_an_invalid_rule_fails(array $change, string $error): void
    {
        $rule = array_merge(TestDocumentRules::rule(), $change);

        self::assertErrors([$error], static fn () => self::parser()->parseAppDocumentRules(['documentRules' => [$rule]]));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidRules(): iterable
    {
        $request = ['kind' => 'test-revise', 'prompt' => 'test-revise'];
        yield 'a slot' => [['slot' => 'build'], 'unknown key "slot"'];
        yield 'a bad id' => [['id' => 'Bad Id'], 'id: must match'];
        yield 'another action' => [['then' => ['pause' => ['reason' => 'x']]], 'must hold one "request" map'];
        yield 'a card request parameter' => [['then' => ['request' => $request + ['limit' => 3]]], 'unknown parameter "limit"'];
        yield 'no kind' => [['then' => ['request' => ['prompt' => 'test-revise']]], 'parameter "kind"'];
        yield 'no prompt' => [['then' => ['request' => ['kind' => 'test-revise']]], 'parameter "prompt"'];
        yield 'retries with no code' => [['then' => ['request' => $request + ['retries' => ['on' => [], 'backoffMinutes' => [1]]]]], 'parameter "retries"'];
        yield 'retries with no wait' => [['then' => ['request' => $request + ['retries' => ['on' => ['failed']]]]], 'parameter "retries"'];
    }

    public function test_a_duplicate_id_fails(): void
    {
        self::assertErrors(['duplicate rule id'], static fn () => self::parser()->parseAppDocumentRules(['documentRules' => [TestDocumentRules::rule(), TestDocumentRules::rule()]]));
    }

    /**
     * @param list<string>      $fragments
     * @param \Closure(): mixed $parse
     */
    private static function assertErrors(array $fragments, \Closure $parse): void
    {
        try {
            $parse();
            self::fail('The parser accepted the rule.');
        } catch (InvalidTemplate $e) {
            foreach ($fragments as $fragment) {
                self::assertStringContainsString($fragment, $e->getMessage());
            }
        }
    }

    private static function parser(): TemplateParser
    {
        return new TemplateParser(
            new Conditions([new CardInSlot(), new TestChangesRequested(), new TestCovered(), new TestBridgeRegistered()]),
            new Actions([new PauseCard()]),
            new TemplatePrompts(sys_get_temp_dir()),
            new TemplateMetricParser(new BuiltInMetricKeys()),
        );
    }
}
