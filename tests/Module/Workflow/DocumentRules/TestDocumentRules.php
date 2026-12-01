<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Bridge\Metric\BuiltInMetricKeys;
use App\Module\Workflow\Action\Actions;
use App\Module\Workflow\Condition\Conditions;
use App\Module\Workflow\Template\AppRules;
use App\Module\Workflow\Template\TemplateMetricParser;
use App\Module\Workflow\Template\TemplateParser;
use App\Module\Workflow\Template\TemplatePrompts;
use Psr\Container\ContainerInterface;

/** The rules.yaml of a test app directory, with one document rule over the test conditions. */
final class TestDocumentRules
{
    public const string RULE_ID = 'test-document-revise';

    public const string KIND = 'test-revise';

    public const string PROMPT_TEXT = 'Revise the document {subjectId}.';

    /** @return array<string, mixed> */
    public static function rule(): array
    {
        return [
            'id' => self::RULE_ID,
            'when' => ['all' => [
                ['test.document.changes_requested' => []],
                ['not' => ['test.document.covered' => []]],
                ['test.document.bridge_registered' => []],
            ]],
            'then' => ['request' => [
                'kind' => self::KIND,
                'prompt' => 'test-revise',
                'retries' => ['on' => ['failed', 'timeout'], 'backoffMinutes' => [2, 3]],
                'checks' => ['The skill is installed'],
            ]],
        ];
    }

    /** The app rules of a test directory, read by a parser that knows the test conditions. */
    public static function appRules(ContainerInterface $container, string $directory): AppRules
    {
        $actions = $container->get(Actions::class);
        $prompts = $container->get(TemplatePrompts::class);
        if (!$actions instanceof Actions || !$prompts instanceof TemplatePrompts) {
            throw new \LogicException('The container holds the parts of the parser.');
        }

        return new AppRules(new TemplateParser(
            new Conditions([new TestChangesRequested(), new TestCovered(), new TestBridgeRegistered()]),
            $actions,
            $prompts,
            new TemplateMetricParser(new BuiltInMetricKeys()),
        ), $directory);
    }

    /**
     * Writes a temporary app directory. The caller removes it.
     *
     * @param list<array<string, mixed>> $cardRules
     */
    public static function directory(array $cardRules = []): string
    {
        $directory = sys_get_temp_dir().'/document-rules-'.bin2hex(random_bytes(6));
        mkdir($directory.'/prompts', recursive: true);
        file_put_contents($directory.'/rules.yaml', json_encode(['rules' => $cardRules, 'documentRules' => [self::rule()]], \JSON_THROW_ON_ERROR));
        file_put_contents($directory.'/prompts/test-revise.md', self::PROMPT_TEXT);

        return $directory;
    }

    public static function remove(string $directory): void
    {
        foreach ([...glob($directory.'/prompts/*') ?: [], ...glob($directory.'/*.yaml') ?: []] as $file) {
            unlink($file);
        }
        rmdir($directory.'/prompts');
        rmdir($directory);
    }
}
