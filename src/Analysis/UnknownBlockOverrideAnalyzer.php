<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyAst\Ast\TagNode;
use SmartyAst\ParseResult;
use SmartyLint\IncludeParser;
use SmartyLint\IssueCollector;

final class UnknownBlockOverrideAnalyzer
{
    public function __construct(private readonly IncludeParser $parser)
    {
    }

    public function analyze(string $path, ParseResult $result, IssueCollector $issues): void
    {
        foreach ($result->ast->children as $node) {
            if ($node instanceof TagNode && strtolower($node->name) === 'extends') {
                $graph = TemplateGraph::inheritance($path, $result, $this->parser);
                if ($graph !== null) {
                    $this->checkOverrides($graph, $path, $issues);
                }
                return;
            }
        }
    }

    private function checkOverrides(TemplateGraph $graph, string $path, IssueCollector $issues): void
    {
        $known = [];
        $chain = [$path => true];
        $parent = $path;
        while (isset($graph->extends[$parent])) {
            $parent = $graph->extends[$parent];
            $chain[$parent] = true;
            foreach ($graph->blockDefinitions[$parent] as $block) {
                $known[$block['name']] = ['path' => $parent] + $block;
            }
            // An intermediate layout can introduce new nested extension points.
            foreach ($graph->blockOverrideLocations[$parent] as $block) {
                if ($block['nested']) {
                    $known[$block['name']] = ['path' => $parent] + $block;
                }
            }
        }

        // Blocks in included templates can be overridden too.
        foreach (array_diff_key($graph->blockDefinitions, $chain) as $included => $blocks) {
            foreach ([...$blocks, ...$graph->blockOverrideLocations[$included]] as $block) {
                $known[$block['name']] ??= ['path' => $included] + $block;
            }
        }

        foreach ($graph->blockOverrideLocations[$path] as $block) {
            $name = $block['name'];
            if ($block['nested'] || isset($known[$name])) {
                continue;
            }

            $message = "No ancestor or included template declares block '{$name}'.";
            $related = [];
            $suggestion = $this->closest($name, array_keys($known));
            if ($suggestion !== null) {
                $message .= " Did you mean '{$suggestion}'?";
                $declaration = $known[$suggestion];
                $related[] = [
                    'path' => $declaration['path'],
                    'line' => $declaration['line'],
                    'col' => $declaration['col'],
                    'message' => "Block '{$suggestion}' declared here.",
                ];
            }
            $issues->add($path, $block['line'], $block['col'], 'WARNING', $message, 'block.unknownOverride', $related);
        }
    }

    /** @param list<string|int> $candidates */
    private function closest(string $name, array $candidates): ?string
    {
        $limit = min(3, intdiv(strlen($name) + 1, 3));
        $best = null;
        $distance = $limit + 1;
        foreach ($candidates as $candidate) {
            $score = levenshtein($name, (string) $candidate);
            if ($score < $distance) {
                $best = (string) $candidate;
                $distance = $score;
            } elseif ($score === $distance) {
                $best = null;
            }
        }
        return $best;
    }
}
