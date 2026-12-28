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
        $incomplete = [];
        foreach ($graph->extends as $child => $_parent) {
            $resolution = new BlockResolution($graph, $child);
            if (!$resolution->overridesComplete) {
                $incomplete[] = $child;
                continue;
            }
            foreach ($resolution->overridden as $path => $names) {
                $overridden[$path] = ($overridden[$path] ?? []) + $names;
            }
        }

        $uncertain = $this->affectedTemplates($graph, $incomplete);
        $issues = [];
        foreach ($graph->blockDefinitions as $path => $definitions) {
            if (isset($uncertain[$path]) || !$graph->hasCompleteLayout($path)) {
                continue;
            }
            foreach ($definitions as $def) {
                if (!isset($overridden[$path][$def['name']])) {
                    $issues[] = $this->makeIssue($path, $def);
                }
            }
        }

        return $issues;
    }

    /**
     * Resolution can stop before it reaches the parent or its included blocks.
     * Follow known references once across all incomplete pages, including cycles.
     *
     * @param list<string> $pending
     * @return array<string,true>
     */
    private function affectedTemplates(TemplateGraph $graph, array $pending): array
    {
        $seen = [];
        while ($pending !== []) {
            $path = array_pop($pending);
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            if (isset($graph->extends[$path])) {
                $pending[] = $graph->extends[$path];
            }
            foreach ($graph->includes[$path] ?? [] as $include) {
                $pending[] = $include['targetPath'];
            }
        }
        return $seen;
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
