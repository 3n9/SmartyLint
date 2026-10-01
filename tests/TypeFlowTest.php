<?php

declare(strict_types=1);

namespace SmartyLint\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SmartyAst\Ast\Node;
use SmartyAst\Parser\SmartyParser;
use SmartyLint\Analysis\TypeInferenceEngine;
use SmartyLint\IssueCollector;
use SmartyLint\Walker\ModifierTypeMismatchWalker;

final class TypeFlowTest extends TestCase
{
    #[DataProvider('templates')]
    public function testTypesAreTakenFromTheUseSite(string $source, int $expectedWarnings): void
    {
        $result = (new SmartyParser())->parseString($source);
        self::assertSame([], $result->diagnostics);
        $types = (new TypeInferenceEngine())->inferAtNodes($result);
        $walker = new ModifierTypeMismatchWalker([], $types);
        $issues = new IssueCollector();
        $walk = function (Node $node) use (&$walk, $walker, $issues): void {
            $walker->onNode($node, 'test.tpl', $issues);
            foreach ($node->children() as $child) {
                $walk($child);
            }
        };
        $walk($result->ast);
        self::assertCount($expectedWarnings, $issues->all());
    }

    public static function templates(): iterable
    {
        yield 'ordered assignments' => ['{assign var="x" value="hello"}{$x|upper}{assign var="x" value=[]}{$x|count}', 0];
        yield 'unknown before assignment' => ['{$x|upper}{assign var="x" value=[]}', 0];
        yield 'known bad use' => ['{assign var="x" value=[]}{$x|upper}{assign var="x" value="hello"}', 1];
        yield 'assignment expression' => ['{$x=[]}{$x|upper}{$x="hello"}{$x|upper}', 1];
        yield 'named shorthand reassigns' => ['{assign var="x" value=[]}{assign $x="hello"}{$x|upper}', 0];
        yield 'positional shorthand reassigns' => ['{assign var="x" value=[]}{assign "x" "hello"}{$x|upper}', 0];
        yield 'append changes type' => ['{assign var="x" value="hello"}{append var="x" value="world"}{$x|count}', 0];
        yield 'named capture is not an assignment' => ['{assign var="x" value=[]}{capture "x"}hello{/capture}{$x|count}', 0];
        yield 'capture assignment changes type' => ['{assign var="x" value=[]}{capture assign="x"}hello{/capture}{$x|upper}', 0];
        yield 'branch isolation' => ['{if $ok}{assign var="x" value=[]}{$x|count}{else}{assign var="x" value="hello"}{$x|upper}{/if}{$x|upper}', 0];
        yield 'branch agreement' => ['{if $ok}{assign var="x" value=[]}{else}{assign var="x" value=[]}{/if}{$x|upper}', 1];
        yield 'optional branch' => ['{if $ok}{assign var="x" value=[]}{/if}{$x|upper}', 0];
        yield 'loop reassignments' => ['{assign var="x" value=[]}{foreach $items as $item}{$x|upper}{assign var="x" value="hi"}{/foreach}', 0];
        yield 'function scope' => ['{assign var="x" value="hi"}{function name="f"}{assign var="x" value=[]}{/function}{$x|upper}', 0];
        yield 'elseif modifier' => ['{assign var="x" value=[]}{if $a}a{elseif $x|upper}b{/if}', 1];
    }
}
