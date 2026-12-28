<?php

declare(strict_types=1);

namespace SmartyLint\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SmartyLint\LintEngine;

final class BlockResolutionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/smartylint_blocks_' . bin2hex(random_bytes(8));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->dir);
    }

    public static function pages(): iterable
    {
        $plain = [
            'page' => '{extends file="base.tpl"}{block name="sidebar"}OUT{/block}',
            'base' => '{include file="part.tpl"}',
            'part' => '{block name="sidebar"}DEFAULT{/block}',
        ];
        yield 'plain include' => [$plain, 'OUT', []];
        yield 'transitive include' => [[
            'base' => '{include file="wrap.tpl"}',
            'wrap' => '{include file="part.tpl"}',
        ] + $plain, 'OUT', []];
        $layout = [
            'part' => '{extends file="root.tpl"}{block name="body"}{block name="sidebar"}INNER{/block}{/block}',
            'root' => '{block name="body"}DEFAULT{/block}',
        ] + $plain;
        yield 'blockless wrapper shares the first layout' => [$layout, 'OUT', []];
        yield 'included layout has independent inheritance' => [[
            'base' => '{include file="part.tpl"}{block name="header"}H{/block}',
        ] + $layout, 'INNERH', ['sidebar']];
        yield 'invalid override cannot supply its own target' => [[
            'page' => '{extends file="base.tpl"}{block name="contnet"}{include file="part.tpl"}{/block}',
            'base' => '{block name="content"}DEFAULT{/block}',
            'part' => '{block name="contnet"}INNER{/block}',
        ], 'DEFAULT', ['contnet']];
        yield 'valid override supplies a sibling target' => [[
            'base' => '{block name="body"}DEFAULT{/block}',
            'page' => '{extends file="base.tpl"}{block name="body"}{include file="part.tpl"}{/block}{block name="sidebar"}OUT{/block}',
        ] + $plain, 'OUT', []];
        $withDefault = ['base' => '{block name="body"}{include file="part.tpl"}{/block}'] + $plain;
        foreach (['' => 'TITLE', ' append' => 'OUTTITLE', ' prepend' => 'TITLEOUT'] as $flag => $output) {
            yield 'replaced body' . $flag => [[
                'page' => '{extends file="base.tpl"}{block name="body"' . $flag . '}TITLE{/block}{block name="sidebar"}OUT{/block}',
            ] + $withDefault, $output, $flag === '' ? ['sidebar'] : []];
        }
        yield 'explicit parent call' => [[
            'page' => '{extends file="base.tpl"}{block name="body"}TITLE{$smarty.block.parent}{/block}{block name="sidebar"}OUT{/block}',
        ] + $withDefault, 'TITLEOUT', []];
        $replacedMiddle = [
            'page' => '{extends file="mid.tpl"}{block name="body"}P{/block}{block name="sidebar"}OUT{/block}',
            'base' => '{block name="body"}[{include file="part.tpl"}]{/block}',
        ] + $plain;
        foreach (['append' => '[OUT]P', 'prepend' => 'P[OUT]'] as $flag => $output) {
            yield "middle $flag survives replacement" => [[
                'mid' => '{extends file="base.tpl"}{block name="body" ' . $flag . '}M{/block}',
            ] + $replacedMiddle, $output, []];
            yield "hidden middle $flag survives replacement" => [[
                'mid' => '{extends file="base.tpl"}{block name="body" ' . $flag . ' hide}M{/block}',
            ] + $replacedMiddle, $output, []];
        }
        $hiddenWrapper = [
            'base' => '{block name="body"}B{/block}',
            'mid' => '{extends file="base.tpl"}{block name="body" hide}[{include file="part.tpl"}]{$smarty.block.child}{/block}',
        ] + $replacedMiddle;
        yield 'hidden middle wraps its child' => [$hiddenWrapper, '[OUT]P', []];
        yield 'hidden middle without a matching child stays hidden' => [[
            'page' => '{extends file="mid.tpl"}{block name="sidebar"}OUT{/block}',
        ] + $hiddenWrapper, 'B', ['sidebar']];
        yield 'hidden middle with a skipped child leaves the base reachable' => [[
            'mid' => '{extends file="base.tpl"}{block name="body" hide}M{/block}',
            'page' => '{extends file="mid.tpl"}{if false}{block name="body"}P{/block}{/if}{block name="sidebar"}OUT{/block}',
        ] + $replacedMiddle, '[OUT]', []];
        yield 'skipping a child cannot reveal a hidden middle body' => [[
            'mid' => '{extends file="base.tpl"}{block name="body" hide}{include file="part.tpl"}{/block}',
            'page' => '{extends file="mid.tpl"}{if false}{block name="body"}P{/block}{/if}{block name="sidebar"}OUT{/block}',
        ] + $hiddenWrapper, 'B', ['sidebar']];
        yield 'conditional child can call its hidden parent' => [[
            'mid' => '{extends file="base.tpl"}{block name="body" hide}{include file="part.tpl"}{/block}',
            'page' => '{extends file="mid.tpl"}{if true}{block name="body"}{$smarty.block.parent}P{/block}{/if}{block name="sidebar"}OUT{/block}',
        ] + $hiddenWrapper, 'OUTP', []];
        foreach (['registered' => '[OUT]', 'skipped' => 'B'] as $state => $output) {
            yield "conditional hidden child over hidden middle ($state)" => [[
                'mid' => '{extends file="base.tpl"}{block name="body" hide}[{include file="part.tpl"}]{/block}',
                'page' => '{extends file="mid.tpl"}{if $x}{block name="body" hide}P{/block}{/if}{block name="sidebar"}OUT{/block}',
            ] + $hiddenWrapper, $output, [], ['x' => $state === 'registered']];
        }
        yield 'middle parent call disappears with its body' => [[
            'mid' => '{extends file="base.tpl"}{block name="body"}{$smarty.block.parent}M{/block}',
        ] + $replacedMiddle, 'P', ['sidebar']];
        yield 'middle append preserves the parent but not its own body' => [[
            'mid' => '{extends file="base.tpl"}{block name="body" append}{include file="part.tpl"}{/block}',
            'base' => '{block name="body"}B{/block}',
        ] + $replacedMiddle, 'BP', ['sidebar']];
        yield 'child callback survives multiple levels' => [[
            'base' => '{block name="body"}{include file="part.tpl"}{$smarty.block.child}{/block}',
            'middle' => '{extends file="base.tpl"}{block name="body"}MID{/block}',
            'page' => '{extends file="middle.tpl"}{block name="body"}TITLE{/block}{block name="sidebar"}OUT{/block}',
        ] + $plain, 'OUTTITLE', []];
        yield 'explicit false does not append' => [[
            'page' => '{extends file="base.tpl"}{block name="body" append=false}TITLE{/block}{block name="sidebar"}OUT{/block}',
        ] + $withDefault, 'TITLE', ['sidebar']];
        yield 'hidden body has no active child' => [[
            'base' => '{block name="body" hide}{include file="part.tpl"}{/block}',
        ] + $plain, '', ['sidebar']];
        yield 'child top-level include registers overrides only' => [[
            'base' => '{block name="body"}TITLE{/block}',
            'page' => '{extends file="base.tpl"}{include file="part.tpl"}{block name="sidebar"}OUT{/block}',
        ] + $plain, 'TITLE', ['sidebar']];
        yield 'nested block shadowed by intermediate replacement' => [[
            'page' => '{extends file="middle.tpl"}{block name="sidebar"}OUT{/block}',
            'middle' => '{extends file="base.tpl"}{block name="body"}MID{/block}',
            'base' => '{block name="body"}{block name="sidebar"}DEFAULT{/block}{/block}',
        ], 'MID', ['sidebar']];
        yield 'only a replaced body contains an unresolved include' => [[
            'page' => '{extends file="base.tpl"}{block name="body"}TITLE{/block}{block name="sidebar"}OUT{/block}',
            'base' => '{block name="body"}{include file=$dynamic}{/block}',
        ], 'TITLE', ['sidebar']];
        yield 'conditional replacement can be skipped' => [[
            'page' => '{extends file="base.tpl"}{if false}{block name="body"}ALT{/block}{/if}{block name="sidebar"}OUT{/block}',
        ] + $withDefault, 'OUT', []];
        $withOverride = ['ovr' => '{block name="body"}ALT{/block}'] + $withDefault;
        yield 'conditional child include can skip an override' => [[
            'page' => '{extends file="base.tpl"}{if false}{include file="ovr.tpl"}{/if}{block name="sidebar"}OUT{/block}',
        ] + $withOverride, 'OUT', []];
        yield 'conditional child include can supply a target' => [[
            'page' => '{extends file="base.tpl"}{if true}{include file="ovr.tpl"}{/if}{block name="sidebar"}OUT{/block}',
            'base' => '{block name="body"}D{/block}',
            'ovr' => '{block name="body"}{include file="part.tpl"}{/block}',
        ] + $plain, 'OUT', []];
        yield 'conditional middle include through a wrapper' => [[
            'page' => '{extends file="middle.tpl"}{block name="sidebar"}OUT{/block}',
            'middle' => '{extends file="base.tpl"}{if false}{include file="wrap.tpl"}{/if}',
            'wrap' => '{include file="ovr.tpl"}',
        ] + $withOverride, 'OUT', []];
        yield 'unconditional second include always replaces the body' => [[
            'page' => '{extends file="base.tpl"}{if false}{include file="ovr.tpl"}{/if}{include file="ovr.tpl"}{block name="sidebar"}OUT{/block}',
        ] + $withOverride, 'ALT', ['sidebar']];
        yield 'conditional include may leave inheritance uninitialized' => [[
            'base' => '{if false}{include file="skip.tpl"}{/if}{include file="part.tpl"}',
            'skip' => '{block name="thing"}X{/block}',
        ] + $layout, 'OUT', []];
        yield 'alternative layouts can share a root without sharing overrides' => [[
            'base' => '{if false}{include file="l1.tpl"}{else}{include file="l2.tpl"}{/if}',
            'l1' => '{extends file="root.tpl"}{block name="body"}L1{/block}',
            'l2' => '{extends file="root.tpl"}',
            'root' => '{block name="body"}{include file="part.tpl"}{/block}',
        ] + $plain, 'OUT', []];
        yield 'both layout branches contribute targets through wrappers' => [[
            'page' => '{extends file="base.tpl"}{block name="one"}A{/block}{block name="two"}B{/block}{block name="missing"}C{/block}',
            'base' => '{if true}{include file="wrap.tpl"}{else}{include file="l2.tpl"}{/if}',
            'wrap' => '{include file="l1.tpl"}',
            'l1' => '{extends file="root.tpl"}{block name="body"}{block name="one"}1{/block}{/block}',
            'l2' => '{extends file="root.tpl"}{block name="body"}{block name="two"}2{/block}{/block}',
            'root' => '{block name="body"}D{/block}',
        ], 'A', ['missing']];
        yield 'nested target preserved by intermediate append' => [[
            'page' => '{extends file="middle.tpl"}{block name="content"}READY{/block}',
            'middle' => '{extends file="base.tpl"}{block name="body" append}{block name="toolbar"}Menu{/block}{/block}',
            'base' => '{block name="body"}{block name="content"}OK{/block}{/block}',
        ], 'READYMenu', []];
        yield 'plain and independent includes in the same page' => [[
            'page' => '{extends file="base.tpl"}{block name="sidebar"}a{/block}{block name="inner"}b{/block}',
            'base' => '{block name="title"}t{/block}{include file="wrap.tpl"}',
            'wrap' => '{include file="part.tpl"}{include file="wrap2.tpl"}',
            'wrap2' => '{include file="layout.tpl"}',
            'layout' => '{extends file="root.tpl"}{block name="body"}{block name="inner"}x{/block}{/block}',
            'root' => '{block name="body"}{/block}',
        ] + $plain, 'tax', ['inner']];
        yield 'replaced intermediate layout' => [[
            'page' => '{extends file="middle.tpl"}{block name="body"}TITLE{/block}{block name="sidebar"}OUT{/block}',
            'middle' => '{extends file="base.tpl"}{block name="body"}{include file="part.tpl"}{/block}',
            'base' => '{block name="body"}DEFAULT{/block}',
        ] + $plain, 'TITLE', ['sidebar']];
    }

    #[DataProvider('pages')]
    public function testRenderedBlocks(array $templates, string $expected, array $unknown, array $variables = []): void
    {
        foreach ($templates as $name => $source) {
            file_put_contents("{$this->dir}/{$name}.tpl", $source);
        }

        // Opt in with an isolated Smarty 5 installation. Only render the
        // fixed fixtures above, never templates from the scanned project.
        if ($autoload = getenv('SMARTYLINT_SMARTY_AUTOLOAD')) {
            require_once $autoload;
            $smarty = new \Smarty\Smarty();
            $smarty->setTemplateDir($this->dir);
            $smarty->setCompileDir($this->dir . '/compiled');
            $smarty->assign($variables);
            self::assertSame($expected, $smarty->fetch('page.tpl'), $smarty::SMARTY_VERSION);
        }

        $engine = new LintEngine();
        $issues = $engine->lintFile($this->dir . '/page.tpl');
        self::assertSame(array_fill(0, count($unknown), 'block.unknownOverride'), array_column($issues, 'ruleId'));
        foreach ($unknown as $index => $name) {
            self::assertStringContainsString("'{$name}'", $issues[$index]->message);
        }

        if (isset($templates['part']) && str_starts_with($templates['part'], '{block name="sidebar"}')) {
            $project = $engine->lintFiles(glob($this->dir . '/*.tpl'), true);
            $unused = array_filter($project, static fn ($issue) =>
                $issue->ruleId === 'block.neverOverridden' && basename($issue->path) === 'part.tpl');
            self::assertCount(in_array('sidebar', $unknown, true) ? 1 : 0, $unused);
        }
    }

    #[TestWith(['{block name="body"}{include file=$widget}{/block}', ['base.tpl', 'part.tpl']])]
    #[TestWith(['{block name="body"}{include file="wrap.tpl"}{/block}', ['base.tpl', 'part.tpl']])]
    #[TestWith(['{include file=$widget}{block name="body"}P{/block}', []])]
    #[TestWith(['{include file="wrap.tpl"}{block name="body"}P{/block}', []])]
    public function testOnlyDynamicOverrideIncludesSuppressUnusedBlocks(string $child, array $expected): void
    {
        $files = [
            'base' => '{block name="body"}D{/block}{block name="footer"}F{/block}{include file="part.tpl"}',
            'part' => '{block name="sidebar"}S{/block}',
            'wrap' => '{include file=$widget}',
            'page' => '{extends file="base.tpl"}' . $child,
        ];
        foreach ($files as $name => $source) {
            file_put_contents("{$this->dir}/{$name}.tpl", $source);
        }
        $issues = (new LintEngine())->lintFiles(glob($this->dir . '/*.tpl'), true);
        $unused = array_filter($issues, static fn ($issue) => $issue->ruleId === 'block.neverOverridden');
        self::assertSame($expected, array_map('basename', array_column($unused, 'path')));
    }

    #[TestWith(['base'])]
    #[TestWith(['middle'])]
    #[TestWith(['page'])]
    public function testParseErrorSkipsUnusedBlocksOnlyInAffectedLayout(string $broken): void
    {
        $files = [
            'base' => '{block name="body"}D{/block}{include file="part.tpl"}',
            'part' => '{block name="sidebar"}D{/block}',
            'middle' => '{extends file="base.tpl"}',
            'page' => '{extends file="middle.tpl"}{block name="body"}A{/block}{block name="sidebar"}B{/block}',
            'other' => '{block name="body"}D{/block}',
        ];
        $files[$broken] .= '{if $x}';
        foreach ($files as $name => $source) {
            file_put_contents("{$this->dir}/{$name}.tpl", $source);
        }

        $issues = (new LintEngine())->lintFiles(glob($this->dir . '/*.tpl'), true);
        $errors = array_filter($issues, static fn ($issue) => $issue->ruleId === 'PARSE001');
        self::assertContains(realpath("{$this->dir}/{$broken}.tpl"), array_column($errors, 'path'));
        $unused = array_filter($issues, static fn ($issue) => $issue->ruleId === 'block.neverOverridden');
        self::assertSame([realpath($this->dir . '/other.tpl')], array_column($unused, 'path'));
    }

    public function testUnusedBlocksDistinguishSameNameInUnrelatedTemplates(): void
    {
        $files = [
            'base' => '{include file="wrap.tpl"}',
            'wrap' => '{include file="part.tpl"}',
            'part' => '{block name="sidebar"}A{/block}',
            'other' => '{block name="sidebar"}B{/block}',
            'page' => '{extends file="base.tpl"}{block name="sidebar"}OUT{/block}',
        ];
        foreach ($files as $name => $source) {
            file_put_contents("{$this->dir}/{$name}.tpl", $source);
        }
        $issues = (new LintEngine())->lintFiles(glob($this->dir . '/*.tpl'), true);
        self::assertSame(['block.neverOverridden'], array_column($issues, 'ruleId'));
        self::assertSame(realpath($this->dir . '/other.tpl'), $issues[0]->path);
    }
}
