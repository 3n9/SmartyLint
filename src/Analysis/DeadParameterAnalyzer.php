<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyLint\Issue;

/**
 * Detects parameters passed to {include} tags that are never referenced
 * inside the included template.
 */
final class DeadParameterAnalyzer
{
    /** @return list<Issue> */
    public function analyze(TemplateGraph $graph): array
    {
        $issues = [];

        foreach ($graph->includes as $callerPath => $edges) {
            foreach ($edges as $edge) {
                $targetPath = $edge['targetPath'];
                $args = $edge['args'];

                if ($args === []) {
                    continue;
                }

                // Only analyse if we have variable-usage data for the target.
                if (!isset($graph->variablesUsed[$targetPath])) {
                    continue;
                }

                foreach ($args as $argName => $_value) {
                    if ($graph->mayUseVariable($targetPath, $argName)) {
                        continue;
                    }

                    $shortTarget = basename($targetPath);
                    $issues[] = new Issue(
                        $callerPath,
                        $edge['line'],
                        $edge['col'],
                        'WARNING',
                        "Dead parameter '\${$argName}' passed to '{$shortTarget}' is never referenced in the included template.",
                        'include.deadParameter',
                    );
                }
            }
        }

        return $issues;
    }

}
