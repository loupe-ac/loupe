<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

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

    /** Writes a temporary app directory. The caller removes it. */
    public static function directory(): string
    {
        $directory = sys_get_temp_dir().'/document-rules-'.bin2hex(random_bytes(6));
        mkdir($directory.'/prompts', recursive: true);
        file_put_contents($directory.'/rules.yaml', json_encode(['rules' => [], 'documentRules' => [self::rule()]], \JSON_THROW_ON_ERROR));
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
