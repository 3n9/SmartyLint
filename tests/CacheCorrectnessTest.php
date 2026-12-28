<?php

declare(strict_types=1);

namespace SmartyLint\Tests;

use PHPUnit\Framework\TestCase;
use SmartyLint\LintApplication;
use SmartyLint\LintCache;
use SmartyLint\LintConfig;
use SmartyLint\LintEngine;

final class CacheCorrectnessTest extends TestCase
{
    public function testCachedDiagnosticsRetainIdsAndRelatedLocationsAndRefreshAfterEdits(): void
    {
        $this->tpl('base', '{block name="content"}ok{/block}');
        $this->tpl('card', '{* @param array $items *}');
        $page = $this->tpl('page', '{extends file="base.tpl"}{block name="contnet"}{include file="card.tpl" items=1}{/block}');
        $cache = $this->tmp . '/cache.json';
        $engine = new LintEngine(cache: new LintCache($cache));
        $issues = $engine->lintFile($page);
        self::assertSame(['block.unknownOverride', 'include.typeMismatch'], array_column($issues, 'ruleId'));
        $engine->saveCache();
        $reloaded = new LintCache($cache);
        self::assertEquals($issues, $reloaded->getIssues($page, (new LintConfig())->fingerprint()));
        $this->tpl('base', '{block name="contnet"}ok{/block}');
        $this->tpl('card', '{* @param int $items *}');
        self::assertSame([], (new LintEngine(cache: $reloaded))->lintFile($page));
    }

    public function testChangingIncludedLayoutInvalidatesBlockResolution(): void
    {
        $page = $this->tpl('page', '{extends file="base.tpl"}{block name="sidebar"}child{/block}');
        $this->tpl('base', '{block name="body"}ok{/block}{include file="part.tpl"}');
        $this->tpl('part', '{block name="sidebar"}default{/block}');
        $this->tpl('root', '{block name="sidebar"}independent{/block}');
        $cache = $this->tmp . '/blocks.json';
        $engine = new LintEngine(cache: new LintCache($cache));
        self::assertSame([], $engine->lintFile($page));
        $engine->saveCache();
        $this->tpl('part', '{extends file="root.tpl"}{block name="sidebar"}inner{/block}');
        $engine = new LintEngine(cache: new LintCache($cache));
        self::assertSame(['block.unknownOverride'], array_column($engine->lintFile($page), 'ruleId'));
        $this->tpl('part', '{block name="sidebar"}restored{/block}');
        self::assertSame([], $engine->lintFile($page));
    }

    public function testReusedEngineRefreshesIncludedTemplates(): void
    {
        $parent = $this->tpl('parent', '{include file="child.tpl"}');
        $this->tpl('child', '{* @param string $a *}{$a}');
        $engine = new LintEngine(cache: new LintCache($this->tmp . '/cache.json'));
        self::assertStringContainsString('parameters: a', $engine->lintFile($parent)[0]->message);
        $this->tpl('child', '{* @param string $b *}{$b}');
        self::assertStringContainsString('parameters: b', $engine->lintFile($parent)[0]->message);
        $engine->saveCache();
        $reloaded = new LintEngine(cache: new LintCache($this->tmp . '/cache.json'));
        self::assertStringContainsString('parameters: b', $reloaded->lintFile($parent)[0]->message);
    }

    public function testCreatingMissingIncludeInvalidatesTheCachedParent(): void
    {
        $parent = $this->tpl('parent', '{include file="new.tpl"}');
        $engine = new LintEngine(cache: new LintCache($this->tmp . '/cache.json'));
        self::assertSame([], $engine->lintFile($parent));
        $this->tpl('new', '{* @param string $required *}{$required}');
        self::assertStringContainsString('parameters: required', $engine->lintFile($parent)[0]->message);
    }

    public function testRootCandidateCreationTakesPrecedenceOverFallback(): void
    {
        mkdir($this->tmp . '/root');
        $parent = $this->tpl('parent', '{include file="child.tpl"}');
        $this->tpl('child', 'fallback');
        $engine = new LintEngine(cache: new LintCache($this->tmp . '/cache.json'), config: new LintConfig(templateRoot: $this->tmp . '/root'));
        self::assertSame([], $engine->lintFile($parent));
        $this->tpl('root/child', '{* @param string $required *}{$required}');
        self::assertStringContainsString('parameters: required', $engine->lintFile($parent)[0]->message);
    }

    public function testRetargetingIncludeSymlinkInvalidatesParent(): void
    {
        $parent = $this->tpl('parent', '{include file="link.tpl"}');
        $first = $this->tpl('first', 'hello');
        $second = $this->tpl('second', '{* @param string $required *}{$required}');
        symlink($first, $this->tmp . '/link.tpl');
        $engine = new LintEngine(cache: new LintCache($this->tmp . '/cache.json'));
        self::assertSame([], $engine->lintFile($parent));
        unlink($this->tmp . '/link.tpl');
        symlink($second, $this->tmp . '/link.tpl');
        self::assertStringContainsString('parameters: required', $engine->lintFile($parent)[0]->message);
    }

    public function testReusedProjectAnalysisRefreshesUsageAfterEdit(): void
    {
        $parent = $this->tpl('parent', '{include file="child.tpl" title="hello"}');
        $child = $this->tpl('child', '{$title}');
        $engine = new LintEngine();
        self::assertSame([], $engine->lintFiles([$parent, $child], true));
        $this->tpl('child', 'unused');
        self::assertCount(1, $engine->lintFiles([$parent, $child], true));
    }

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/smartylint_cache_test_' . uniqid();
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->tmp);
    }

    private function tpl(string $name, string $source): string
    {
        $path = $this->tmp . '/' . $name . '.tpl';
        file_put_contents($path, $source);
        return $path;
    }

    public function testLibraryCacheDistinguishesAllRuleThresholds(): void
    {
        $path = $this->tpl('page', '{$x|upper|lower|escape}{if $a && $b && $c}yes{/if}');
        $cache = new LintCache($this->tmp . '/cache.json');
        $strict = new LintEngine(cache: $cache, config: new LintConfig(maxModifierChain: 2, maxConditionOperands: 2));
        $relaxed = new LintEngine(cache: $cache, config: new LintConfig(maxModifierChain: 10, maxConditionOperands: 10));
        self::assertCount(2, $strict->lintFile($path));
        self::assertSame([], $relaxed->lintFile($path));
        self::assertCount(2, $strict->lintFile($path));
    }

    public function testCliReloadsThresholdsInsteadOfReturningCachedWarnings(): void
    {
        $path = $this->tpl('page', '{$x|upper|lower|escape}');
        $cwd = getcwd();
        chdir($this->tmp);
        try {
            foreach ([2 => 1, 10 => 0] as $threshold => $expected) {
                file_put_contents('.smartylintrc.json', json_encode(['maxModifierChain' => $threshold]));
                ob_start();
                try {
                    $exit = (new LintApplication())->run(['smarty-lint', '--json', $path]);
                    $output = ob_get_contents();
                } finally {
                    ob_end_clean();
                }
                self::assertSame($expected, $exit);
                self::assertCount($expected, json_decode($output, true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            chdir($cwd);
            @unlink(sys_get_temp_dir() . '/smartylint-' . md5($this->tmp) . '.json');
        }
    }
}
