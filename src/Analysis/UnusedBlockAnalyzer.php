<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyLint\Issue;

/**
 * Detects {block} definitions in parent templates that are never overridden
 * by any child template that extends the parent.
 */
final class UnusedBlockAnalyzer
{
    /** @return list<Issue> */
    public function analyze(TemplateGraph $graph): array
    {
        $overridden = [];
        foreach ($graph->extends as $child => $_parent) {
            $resolution = new BlockResolution($graph, $child);
            foreach ($resolution->overridden as $path => $names) {
                $overridden[$path] = ($overridden[$path] ?? []) + $names;
            }
        }

        $issues = [];
        foreach ($graph->blockDefinitions as $path => $definitions) {
            foreach ($definitions as $def) {
                if (!isset($overridden[$path][$def['name']])) {
                    $issues[] = $this->makeIssue($path, $def);
                }
            }
        }

        return $issues;
    }

    /** @param array{name:string,line:int,col:int} $def */
    private function makeIssue(string $path, array $def): Issue
    {
        return new Issue(
            $path,
            $def['line'],
            $def['col'],
            'WARNING',
            "Block '{$def['name']}' is defined but never overridden by any extending template.",
            'block.neverOverridden',
        );
    }
}
