<?php

declare(strict_types=1);

namespace SmartyLint\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SmartyLint\LintConfig;

final class ConfigCliTest extends LintTestCase
{
    private string $dir;
    private string $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/smartylint_cli_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->config = $this->dir . '/.smartylintrc.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->config)) {
            unlink($this->config);
        }
        rmdir($this->dir);
    }

    private function json(array $args): array
    {
        [$exit, $stdout, $stderr] = $this->runBin($args);
        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    private function rejected(array $args, string $reason): void
    {
        [$exit, $stdout, $stderr] = $this->runBin($args);
        self::assertSame(2, $exit, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString($reason, $stderr);
    }

    public function testDefaultsAndExplicitMissingFile(): void
    {
        $report = $this->json(['--show-config']);
        self::assertNull($report['configFile']);
        self::assertSame([], $report['overrides']);
        self::assertSame(get_object_vars(new LintConfig()), $report['effective']);
        $this->rejected(['--config', $this->config, '--validate-config'], $this->config);
    }

    public function testLibraryCallersCanOptIntoStrictFileLoading(): void
    {
        file_put_contents($this->config, '{"maxNestingDepth":0}');
        self::assertSame(5, LintConfig::fromFile($this->config)->maxNestingDepth);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maxNestingDepth');
        LintConfig::fromFile($this->config, strict: true);
    }

    public function testConfigChecksAndHelpDoNotNeedTemplates(): void
    {
        file_put_contents($this->config, '{"$schema":"./smartylint.schema.json","maxScanDepth":null}');
        [$exit, $stdout, $stderr] = $this->runBin(['--validate-config', '--template-root=' . $this->dir]);
        self::assertSame(0, $exit);
        self::assertStringContainsString(realpath($this->config), $stdout);
        self::assertSame('', $stderr);
        [$exit, $stdout, $stderr] = $this->runBin(['--help']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('--show-config', $stdout);
        self::assertSame('', $stderr);
    }

    public function testReportsMultipleInvalidFieldsAndTheirLocations(): void
    {
        file_put_contents($this->config, '{"strictRules":["MissingTemplate","Unknown"],"maxNestingDepth":0}');
        [$exit, $out, $err] = $this->runBin(['--config', $this->config, '--show-config']);
        self::assertSame(2, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString($this->config, $err);
        self::assertStringContainsString('strictRules[1]', $err);
        self::assertStringContainsString('maxNestingDepth', $err);
    }

    public function testUnreadableFilesFailEvenAlongsideCleanFiles(): void
    {
        $file = $this->dir . '/unreadable.tpl';
        file_put_contents($file, 'ok');
        try {
            chmod($file, 0000);
            if (is_readable($file)) {
                self::markTestSkipped('This account can read files regardless of permission bits.');
            }
            $this->rejected(['--json', 'project/partials/stats.tpl', $file], 'not readable');
            $this->rejected(['--validate-config', '--config', $file], 'Cannot read configuration');
        } finally {
            chmod($file, 0600);
            unlink($file);
        }
    }

    public function testConfigDiscoveryAndOverridesMatchLinting(): void
    {
        file_put_contents($this->config, json_encode([
            'disabledRules' => ['deprecatedtag'],
            'strictRules' => ['missingtemplate'],
            'maxScanDepth' => 3,
            'excludePatterns' => ['*.bak'],
        ]));
        $args = [
            '--template-root', $this->dir, '--enable=MissingTemplate', '--enable', 'unescapedvariable',
            '--max-depth=0', '--exclude', 'skip.tpl',
        ];
        $report = $this->json(['--show-config', ...$args]);
        self::assertSame(realpath($this->config), $report['configFile']);
        self::assertSame(0, $report['overrides']['maxScanDepth']);
        self::assertSame(['skip.tpl'], $report['overrides']['excludePatterns']);
        self::assertSame(['*.bak', 'skip.tpl'], $report['effective']['excludePatterns']);
        self::assertSame(['MissingTemplate', 'UnescapedVariable'], $report['effective']['strictRules']);
        self::assertSame(['DeprecatedTag'], $report['effective']['disabledRules']);
        self::assertSame(0, $report['effective']['maxScanDepth']);
        self::assertSame($report, $this->json(['--validate-config', '--json', ...$args]));
        self::assertSame([], $this->json(['--json', '--config=' . $this->config, 'errors/deprecated.tpl']));
    }

    public static function invalidConfigs(): iterable
    {
        yield 'malformed' => ['{"disabledRules":', 'Invalid JSON'];
        yield 'empty' => ['', 'Invalid JSON'];
        yield 'list' => ['[]', 'JSON object'];
        yield 'null' => ['null', 'JSON object'];
        yield 'misspelled key' => ['{"maxNestingDepht":2}', "Did you mean 'maxNestingDepth'"];
        yield 'misspelled rule' => ['{"disabledRules":["UnusedAsign"]}', "Did you mean 'UnusedAssign'"];
        yield 'wrong rule group' => ['{"strictRules":["DeprecatedTag"]}', 'enabled by default'];
        yield 'disabled opt-in' => ['{"disabledRules":["MissingTemplate"]}', 'already off by default'];
        yield 'disabled always-on' => ['{"disabledRules":["IncludeCycleDetector"]}', 'always runs'];
        yield 'disabled project' => ['{"disabledRules":["DeadParameterAnalyzer"]}', '--find-unused'];
        yield 'object instead of list' => ['{"strictRules":{}}', 'array of strings'];
        yield 'non-string' => ['{"excludePatterns":[false]}', 'excludePatterns[0]'];
        yield 'negative depth' => ['{"maxScanDepth":-1}', 'maxScanDepth'];
        yield 'zero threshold' => ['{"maxModifierChain":0}', 'maxModifierChain'];
        yield 'string threshold' => ['{"maxConditionOperands":"5"}', 'maxConditionOperands'];
        yield 'invalid root' => ['{"templateRoot":42}', 'templateRoot'];
        yield 'missing prerequisite' => [
            '{"disabledRules":["UnknownBlockOverride"],"strictRules":["PossibleBlockTypo"]}',
            'requires UnknownBlockOverride',
        ];
    }

    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigFailsBeforeScanning(string $source, string $reason): void
    {
        file_put_contents($this->config, $source);
        $this->rejected(['--validate-config', '--config', $this->config], $reason);
        $this->rejected(['--template-root', $this->dir, '--json', 'project/partials/stats.tpl'], $reason);
    }

    public function testInvalidInputCannotBeMaskedByCleanFiles(): void
    {
        $file = 'project/partials/stats.tpl';
        $this->rejected(['--json', $file, 'missing.tpl'], 'missing.tpl');
        $this->rejected(['--json', $file, 'project'], 'use --recursive');
        $this->rejected(['--template-root', 'missing-root', $file], 'missing-root');
        $this->rejected(['--enable', 'UnescapedVariabl', $file], "Did you mean 'UnescapedVariable'");
        $this->rejected(['--enable', 'includecycledetector', $file], 'always runs');
        $this->rejected(['--enable', 'UnusedBlockAnalyzer', $file], '--find-unused');
        $this->rejected(['--enabl', 'MissingTemplate', $file], "Did you mean '--enable'");
    }

    public function testMissingValuesAndConflictingModes(): void
    {
        foreach (['--config', '--enable', '--template-root', '--max-depth', '--format', '--exclude', '--explain'] as $flag) {
            $this->rejected([$flag, '--json'], 'Missing value');
            $this->rejected([$flag . '='], 'Missing value');
        }
        $this->rejected(['--show-config', '--find-unused'], 'lint filters');
        $this->rejected(['--validate-config', '--list-rules'], 'Cannot combine');
        $this->rejected(['--max-depth=9999999999999999999999', '--show-config'], 'Invalid --max-depth');
    }

    public function testRuleDiscoveryAndSchemaAgree(): void
    {
        $rules = $this->json(['--list-rules', '--json']);
        $ids = array_column($rules, 'id');
        self::assertSame($ids, array_unique($ids));
        self::assertContains('template.cycle', $ids);
        self::assertContains('block.neverOverridden', $ids);
        $schema = $this->json(['--config-schema']);
        self::assertFalse($schema['additionalProperties']);
        foreach (new LintConfig() as $key => $default) {
            self::assertSame($default, $schema['properties'][$key]['default']);
        }
        foreach (['strictRules' => 'opt-in', 'disabledRules' => 'default'] as $key => $mode) {
            $items = $schema['properties'][$key]['items'];
            $names = array_column(array_filter($rules, static fn ($rule) => $rule['mode'] === $mode), 'name');
            self::assertSame(array_values(array_unique($names)), $items['examples']);
            foreach ($names as $name) {
                self::assertMatchesRegularExpression('/' . $items['pattern'] . '/', strtolower($name));
            }
        }
        $rows = $this->json(['--explain=IncludeParameter', '--json']);
        self::assertSame(['include.missingParameter', 'include.typeMismatch'], array_column($rows, 'id'));
        [$exit, $out] = $this->runBin(['--explain', 'variable.unescaped']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('--enable UnescapedVariable', $out);
        $this->rejected(['--explain', 'variable.unescape'], "Did you mean 'variable.unescaped'");
    }
}
