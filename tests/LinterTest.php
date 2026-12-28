<?php

declare(strict_types=1);

namespace SmartyLint\Tests;

use PHPUnit\Framework\TestCase;
use SmartyAst\Ast\Node;
use SmartyLint\IssueCollector;
use SmartyLint\Linter;
use SmartyLint\LintConfig;
use SmartyLint\Issue;
use SmartyLint\Output\CheckstyleFormatter;
use SmartyLint\Output\SarifFormatter;

/**
 * Integration tests for the Linter class with real template content.
 * Covers parser error surfacing, walker results, caching, and large templates.
 */
final class LinterTest extends TestCase
{
    private string $tmp;
    private Linter $linter;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/smartylint_linter_' . uniqid();
        mkdir($this->tmp);
        $this->linter = new Linter();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmp . '/*.tpl'));
        rmdir($this->tmp);
    }

    private function tpl(string $name, string $content): string
    {
        $path = $this->tmp . '/' . $name . '.tpl';
        file_put_contents($path, $content);
        return $path;
    }

    // ------------------------------------------------------------------
    // Parser diagnostics surfaced as issues
    // ------------------------------------------------------------------

    public function testParserErrorSurfacedAsIssue(): void
    {
        $path = $this->tpl('broken', '{if $x > 1}open without close');
        $issues = $this->linter->lintFile($path);
        $severities = array_column($issues, 'severity');
        $this->assertNotEmpty($issues);
        // Parser error should appear with ERROR or WARNING severity
        $this->assertNotEmpty(array_filter($severities, static fn ($s) => in_array($s, ['ERROR', 'WARNING'])));
    }

    public function testParserCodesAndIndependentRuleIdsSurviveFormatting(): void
    {
        $path = $this->tpl('codes', '{assign var="a" value=2}{$smarty.get.y}{if $x}unfinished');
        $issues = $this->linter->lintFile($path);
        $ids = array_column($issues, 'ruleId');
        self::assertContains('variable.unusedAssign', $ids);
        self::assertContains('variable.superglobalAccess', $ids);
        self::assertNotContains('SMARTYLINT001', $ids);
        self::assertStringStartsWith('[' . $ids[0] . ']', $issues[0]->message);
        $issues[] = new Issue($path, 1, 1, 'WARNING', '[OTHER001] Reworded', 'variable.unusedAssign');
        $run = json_decode((new SarifFormatter())->format($issues), true, flags: JSON_THROW_ON_ERROR)['runs'][0];
        self::assertSame(array_column($issues, 'ruleId'), array_column($run['results'], 'ruleId'));
        self::assertCount(count(array_unique($ids)), $run['tool']['driver']['rules']);
        self::assertStringContainsString('source="variable.unusedAssign"', (new CheckstyleFormatter())->format($issues));
    }

    public function testIncludeChecksArgumentTypesAtTheCallSite(): void
    {
        $child = $this->tpl('card', <<<'TPL'
            {*
             * @param array $rows
             * @param bool $enabled
             *}
            {* @param string $caption *}
            <table></table>
            {* @param int $bodyOnly *}
            TPL);
        $path = $this->tpl('caller', <<<'TPL'
            {* @param string $title *}
            {* @param string $items *}
            {include file="card.tpl" rows=$items enabled=true caption=$title}
            {assign var="items" value=[]}
            {include file="card.tpl" rows=$items enabled=$flag caption="Title"}
            {include file="card.tpl" rows=[] enabled="yes" caption=42}
            TPL);
        $issues = (new Linter(config: new LintConfig(disabledRules: ['ModifierTypeMismatch'])))->lintFile($path);
        self::assertSame(array_fill(0, 3, 'include.typeMismatch'), array_column($issues, 'ruleId'));
        self::assertSame([3, 6, 6], array_column($issues, 'line'));
        self::assertSame(26, $issues[0]->col);
        self::assertStringContainsString("expects array, received string", $issues[0]->message);
        $related = array_merge(...array_column($issues, 'relatedLocations'));
        self::assertSame([2, 3, 5], array_column($related, 'line'));
        self::assertSame(realpath($child), $related[0]['path']);
        $result = json_decode((new SarifFormatter())->format($issues), true)['runs'][0]['results'][0];
        self::assertSame(2, $result['relatedLocations'][0]['physicalLocation']['region']['startLine']);
        self::assertSame([], (new Linter(config: new LintConfig(disabledRules: ['IncludeParameter'])))->lintFile($path));
    }

    public function testControlAttributesAndUnknownValuesAreNotTypeErrors(): void
    {
        $this->tpl('card', <<<'TPL'
            {* @param string $assign *}
            {* @param int $cache_id *}
            {* @param Product $product *}
            {* @param array $rows *}
            TPL);
        $page = $this->tpl('page', '{include file="card.tpl" assign="out" cache_id="abc" product=1 rows=$unknown}');
        self::assertSame([], $this->linter->lintFile($page));
    }

    public function testTypoPointsToChildAndSuggestsGrandparentBlock(): void
    {
        $base = $this->tpl('base', '{block name="body"}{block name="content"}OK{/block}{/block}');
        $this->tpl('layout', '{extends file="base.tpl"}{block name="body" append}{block name="toolbar"}Menu{/block}{/block}');
        $page = $this->tpl('page', <<<'TPL'
            {extends file="layout.tpl"}
            {block name="toolbar"}custom{/block}
            {block name="contnet"}page{/block}
            TPL);
        $issues = $this->linter->lintFile($page);
        self::assertSame(['block.unknownOverride'], array_column($issues, 'ruleId'));
        self::assertSame(3, $issues[0]->line);
        self::assertStringContainsString("Did you mean 'content'?", $issues[0]->message);
        self::assertSame(realpath($base), $issues[0]->relatedLocations[0]['path']);
        self::assertSame([], (new Linter(config: new LintConfig(disabledRules: ['UnknownBlockOverride'])))->lintFile($page));
        $this->tpl('page', '{extends file="layout.tpl"}{block name="content"}OK{/block}');
        self::assertSame([], $this->linter->lintFile($page));
    }

    public function testUnquotedAndShorthandBlockNamesParticipateInInheritance(): void
    {
        $this->tpl('base', '{block name=title}OK{/block}');
        $page = $this->tpl('page', '{extends "base.tpl"}{block titel}bad{/block}');
        $issues = $this->linter->lintFile($page);
        self::assertSame(['block.unknownOverride'], array_column($issues, 'ruleId'));
        self::assertStringContainsString("Did you mean 'title'?", $issues[0]->message);
    }

    public function testIntIsAcceptedForFloatParametersButNotTheReverse(): void
    {
        $this->tpl('card', '{* @param float $price *}{* @param int $count *}');
        $page = $this->tpl('page', <<<'TPL'
            {assign var="whole" value=2}
            {include file="card.tpl" price=1 count=1}
            {include file="card.tpl" price=$whole count=$whole}
            {include file="card.tpl" price="1" count=1.5}
            TPL);
        $issues = $this->linter->lintFile($page);
        self::assertSame(['include.typeMismatch', 'include.typeMismatch'], array_column($issues, 'ruleId'));
        self::assertSame([4, 4], array_column($issues, 'line'));
    }

    public function testBlocksInIncludedTemplatesCanBeOverridden(): void
    {
        $this->tpl('part', '{block name="sidebar"}default{/block}');
        $this->tpl('wrap', '{include file="part.tpl"}{include file="wrap2.tpl"}');
        $this->tpl('wrap2', '{include file="layout.tpl"}');
        $this->tpl('layout', '{extends file="root.tpl"}{block name="body"}{block name="inner"}x{/block}{/block}');
        $this->tpl('root', '{block name="body"}{/block}');
        $this->tpl('base', '{block name="title"}t{/block}{include file="wrap.tpl"}');
        $page = $this->tpl('page', '{extends file="base.tpl"}{block name="sidebar"}a{/block}{block name="inner"}b{/block}');
        $issues = $this->linter->lintFile($page);
        self::assertSame(['block.unknownOverride'], array_column($issues, 'ruleId'));
        self::assertStringContainsString("'inner'", $issues[0]->message);

        $this->tpl('page', '{extends file="base.tpl"}{block name="sidebra"}a{/block}');
        $issues = $this->linter->lintFile($page);
        self::assertSame(['block.unknownOverride'], array_column($issues, 'ruleId'));
        self::assertStringEndsWith('part.tpl', $issues[0]->relatedLocations[0]['path']);

        // The page's own include can introduce the block as well.
        $this->tpl('base', '{block name="title"}t{/block}');
        $this->tpl('page', '{extends file="base.tpl"}{block name="title"}{include file="part.tpl"}{/block}{block name="sidebar"}a{/block}');
        self::assertSame([], $this->linter->lintFile($page));
    }

    public function testUnresolvedIncludesSuppressUnknownOverrideWarnings(): void
    {
        $page = $this->tpl('page', '{extends file="base.tpl"}{block name="other"}a{/block}');
        $this->tpl('partial', '{include file=$dynamic}');
        foreach (['{include file=$dynamic}', '{include file="missing.tpl"}', '{include file="partial.tpl"}'] as $include) {
            $this->tpl('base', '{block name="title"}t{/block}' . $include);
            self::assertNotContains('block.unknownOverride', array_column($this->linter->lintFile($page), 'ruleId'));
        }
    }

    public function testAmbiguousNamesAndIncompleteInheritanceAreConservative(): void
    {
        $page = $this->tpl('page', '{extends file="base.tpl"}{block name="cats"}ok{/block}');
        $this->tpl('base', '{block name="caps"}a{/block}{block name="cars"}b{/block}');
        $issues = $this->linter->lintFile($page);
        self::assertSame(['block.unknownOverride'], array_column($issues, 'ruleId'));
        self::assertSame([], $issues[0]->relatedLocations);
        self::assertStringNotContainsString('Did you mean', $issues[0]->message);
        foreach (['{extends file="missing.tpl"}', '{extends file=$parent}', '{extends file="page.tpl"}', '{if $bad}'] as $source) {
            $this->tpl('base', $source);
            self::assertNotContains('block.unknownOverride', array_column($this->linter->lintFile($page), 'ruleId'));
        }
    }

    public function testCleanTemplateProducesNoIssues(): void
    {
        $path = $this->tpl('clean', '<p>{$name|escape}</p>');
        $issues = $this->linter->lintFile($path);
        $this->assertSame([], $issues);
    }

    // ------------------------------------------------------------------
    // Deprecated tags
    // ------------------------------------------------------------------

    public function testDeprecatedPhpTagReported(): void
    {
        $path = $this->tpl('dep', '{php}echo 1;{/php}');
        $issues = $this->linter->lintFile($path);
        $this->assertNotEmpty(array_filter($issues, static fn ($i) => str_contains($i->message, '{php}')));
    }

    public function testDeprecatedInsertTagReported(): void
    {
        $path = $this->tpl('ins', '{insert name="ad"}');
        $issues = $this->linter->lintFile($path);
        $this->assertNotEmpty(array_filter($issues, static fn ($i) => str_contains($i->message, '{insert}')));
    }

    // ------------------------------------------------------------------
    // Relative paths
    // ------------------------------------------------------------------

    public function testRelativeIncludePathReported(): void
    {
        $path = $this->tpl('rel', '{include file="../other.tpl"}');
        $issues = $this->linter->lintFile($path);
        $this->assertNotEmpty(array_filter($issues, static fn ($i) => str_contains($i->message, '../')));
    }

    public function testAbsoluteIncludePathNotReported(): void
    {
        $path = $this->tpl('abs', '{include file="/absolute/path.tpl"}');
        $issues = $this->linter->lintFile($path);
        $relIssues = array_filter($issues, static fn ($i) => str_contains($i->message, './') || str_contains($i->message, '../'));
        $this->assertCount(0, $relIssues);
    }

    // ------------------------------------------------------------------
    // Unused captures
    // ------------------------------------------------------------------

    public function testUnusedCaptureNameWarned(): void
    {
        $path = $this->tpl('cap', '{capture name="unused_block"}<b>x</b>{/capture}<p>no use</p>');
        $issues = $this->linter->lintFile($path);
        $this->assertNotEmpty(array_filter($issues, static fn ($i) => str_contains($i->message, 'unused_block')));
    }

    public function testUsedCaptureNotWarned(): void
    {
        $path = $this->tpl('capused', '{capture name="blk"}<b>x</b>{/capture}{$smarty.capture.blk}');
        $issues = $this->linter->lintFile($path);
        $captureIssues = array_filter($issues, static fn ($i) => str_contains($i->message, "'blk'"));
        $this->assertCount(0, $captureIssues);
    }

    // ------------------------------------------------------------------
    // Include cycle detection
    // ------------------------------------------------------------------

    public function testIncludeCycleDetected(): void
    {
        $a = $this->tpl('cyc_a', '{include file="cyc_b.tpl"}');
        $b = $this->tpl('cyc_b', '{include file="cyc_a.tpl"}');

        $issuesA = $this->linter->lintFile($a);
        $cycleIssues = array_filter($issuesA, static fn ($i) => str_contains(strtolower($i->message), 'cycle'));
        $this->assertNotEmpty($cycleIssues);
    }

    public function testExtendsCycleDetected(): void
    {
        $a = $this->tpl('ext_cyc_a', '{extends file="ext_cyc_b.tpl"}');
        $b = $this->tpl('ext_cyc_b', '{extends file="ext_cyc_a.tpl"}');

        $issuesA = $this->linter->lintFile($a);
        $cycleIssues = array_filter($issuesA, static fn ($i) => str_contains(strtolower($i->message), 'cycle'));
        $this->assertNotEmpty($cycleIssues);
    }

    public function testSharedIncludesStillReportCyclesOnTheActivePath(): void
    {
        $page = $this->tpl('page', '{include file="left.tpl"}{include file="right.tpl"}');
        $this->tpl('left', '{include file="shared.tpl"}');
        $this->tpl('right', '{include file="shared.tpl"}{include file="child.tpl"}');
        $this->tpl('shared', 'OK');
        $child = $this->tpl('child', '{include file="right.tpl"}');

        $issues = $this->linter->lintFile($page);
        self::assertSame(['template.cycle'], array_column($issues, 'ruleId'));
        self::assertSame(realpath($child), $issues[0]->path);
    }

    // ------------------------------------------------------------------
    // Include parameter validation
    // ------------------------------------------------------------------

    public function testMissingRequiredIncludeParamWarned(): void
    {
        $included = $this->tpl('required_inc', "{* @param string \$name Required name *}\n<p>{\$name}</p>");
        $caller   = $this->tpl('required_call', '{include file="required_inc.tpl"}');

        $issues = $this->linter->lintFile($caller);
        $paramIssues = array_filter($issues, static fn ($i) => str_contains($i->message, 'name'));
        $this->assertNotEmpty($paramIssues);
    }

    // ------------------------------------------------------------------
    // Large / complex template
    // ------------------------------------------------------------------

    public function testLargeTemplateWithManyConstructsLintsFast(): void
    {
        // Generate a large template with nested ifs, foreaches, modifiers
        $lines = [
            '{* Large template stress test *}',
            '{foreach $items as $item}',
        ];
        for ($i = 0; $i < 50; $i++) {
            $lines[] = "  {if \$item.type eq 'a'}<a href=\"{\$item.url|escape}\">{\$item.label|escape}</a>{/if}";
            $lines[] = "  {if \$item.value gt 0}<span class=\"pos\">+{\$item.value}</span>{elseif \$item.value lt 0}<span class=\"neg\">{\$item.value}</span>{else}<span>0</span>{/if}";
        }
        $lines[] = '{/foreach}';
        $lines[] = '{foreach $tags as $tag}{$tag|escape}{if !$tag@last}, {/if}{/foreach}';
        $lines[] = '{if $user.active and $user.verified}<b>Verified</b>{/if}';
        $lines[] = '{$data.items|@count} items';

        $path = $this->tpl('large', implode("\n", $lines));
        $start = microtime(true);
        $issues = $this->linter->lintFile($path);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(2.0, $elapsed, 'Large template should lint in under 2 seconds');
        $this->assertSame([], $issues);
    }

    public function testTemplateWithAllOperatorTypes(): void
    {
        $path = $this->tpl('ops', implode("\n", [
            '{if $a and $b}and{/if}',
            '{if $a or $b}or{/if}',
            '{if $a && $b}amp{/if}',
            '{if $a || $b}pipe{/if}',
            '{if $x eq $y}eq{/if}',
            '{if $x ne $y}ne{/if}',
            '{if $x gt $y}gt{/if}',
            '{if $x lt $y}lt{/if}',
            '{if $x gte $y}gte{/if}',
            '{if $x lte $y}lte{/if}',
            '{if $x mod 2 eq 0}even{/if}',
            '{if $x is div by 3}div{/if}',
            '{if $x is even}even{/if}',
            '{if $x is odd}odd{/if}',
            '{if $x is not in $arr}not-in{/if}',
            '{if $email matches "/^[^@]+@[^@]+$/"}valid{/if}',
        ]));

        $issues = $this->linter->lintFile($path);
        $errors = array_filter($issues, static fn ($i) => $i->severity === 'ERROR');
        $this->assertCount(0, $errors, 'All operator forms should parse without errors');
    }

    public function testTemplateWithDeepNesting(): void
    {
        $open  = str_repeat("{if \$x}\n", 20);
        $close = str_repeat("{/if}\n", 20);
        $path = $this->tpl('deep', $open . '<p>deep</p>' . $close);
        $issues = $this->linter->lintFile($path);
        $errors = array_filter($issues, static fn ($i) => $i->severity === 'ERROR');
        $this->assertCount(0, $errors);
    }

    public function testTemplateWithComplexStringInterpolation(): void
    {
        $path = $this->tpl('interp', implode("\n", [
            '{$item="hello world"}',
            '{"Hello $name, welcome to {$site.name}!"}',
            '{include file="sub.tpl" msg="Value: {$value|escape}"}',
            '{$arr = [1, 2, 3]}',
            '{assign var="data" value=[\'key\' => \'val\', \'nested\' => [\'a\' => 1]]}',
        ]));
        $issues = $this->linter->lintFile($path);
        $errors = array_filter($issues, static fn ($i) => $i->severity === 'ERROR');
        $this->assertCount(0, $errors);
    }

    // ------------------------------------------------------------------
    // Edge cases
    // ------------------------------------------------------------------

    public function testEmptyTemplateProducesNoIssues(): void
    {
        $path = $this->tpl('empty', '');
        $issues = $this->linter->lintFile($path);
        $this->assertSame([], $issues);
    }

    public function testTemplateWithOnlyCommentsProducesNoIssues(): void
    {
        $path = $this->tpl('comments', '{* This is a comment *}{* Another comment *}');
        $issues = $this->linter->lintFile($path);
        $this->assertSame([], $issues);
    }

    public function testTemplateWithUnicodeContent(): void
    {
        // Unicode content outside Smarty tags is fine; variable names must be ASCII
        $path = $this->tpl('unicode', '<p>Héllo Wörld — {$greeting|escape}</p><span>日本語コンテンツ</span>{if $active}yes{/if}');
        $issues = $this->linter->lintFile($path);
        $errors = array_filter($issues, static fn ($i) => $i->severity === 'ERROR');
        $this->assertCount(0, $errors);
    }

    public function testNonExistentFileReturnsErrorIssue(): void
    {
        $issues = $this->linter->lintFile('/nonexistent/path/template.tpl');
        $this->assertNotEmpty($issues);
        $this->assertSame('ERROR', $issues[0]->severity);
    }

    public function testMultipleCapturesOnlyUnusedOnesWarned(): void
    {
        $path = $this->tpl('multicap', implode("\n", [
            '{capture name="used"}<b>used</b>{/capture}',
            '{capture name="unused_one"}<i>x</i>{/capture}',
            '{capture name="unused_two"}<i>y</i>{/capture}',
            '{$smarty.capture.used}',
        ]));
        $issues = $this->linter->lintFile($path);
        $warnMessages = array_map(static fn ($i) => $i->message, array_filter($issues, static fn ($i) => $i->severity === 'WARNING'));

        $this->assertTrue(array_reduce($warnMessages, static fn ($c, $m) => $c || str_contains($m, 'unused_one'), false));
        $this->assertTrue(array_reduce($warnMessages, static fn ($c, $m) => $c || str_contains($m, 'unused_two'), false));
        $this->assertFalse(array_reduce($warnMessages, static fn ($c, $m) => $c || str_contains($m, "'used'"), false));
    }
}
