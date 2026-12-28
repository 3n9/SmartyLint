<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyAst\Ast\TagNode;
use SmartyAst\ParseResult;
use SmartyLint\IncludeParser;
use SmartyLint\IssueCollector;

final class UnknownBlockOverrideAnalyzer
{
    public function __construct(
        private readonly IncludeParser $parser,
        private readonly bool $reportPossibleTypos = false,
    ) {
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
        $resolution = new BlockResolution($graph, $path);
        if (!$resolution->complete && !$this->reportPossibleTypos) {
            return;
        }
        $known = $resolution->known;
        foreach ($graph->blockOverrideLocations[$path] as $block) {
            $name = $block['name'];
            if ($block['nested'] || isset($known[$name])) {
                continue;
            }

            $suggestion = $this->closest($name, array_keys($known));
            if (!$resolution->complete && $suggestion === null) {
                continue;
            }
            $message = $resolution->complete
                ? "No reachable block matches override '{$name}'."
                : "Possible typo in block '{$name}'. Some template dependencies could not be checked.";
            $related = [];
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
            $ruleId = $resolution->complete ? 'block.unknownOverride' : 'block.possibleTypo';
            $issues->add($path, $block['line'], $block['col'], 'WARNING', $message, $ruleId, $related);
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
