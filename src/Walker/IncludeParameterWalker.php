<?php

declare(strict_types=1);

namespace SmartyLint\Walker;

use SmartyAst\Ast\Node;
use SmartyAst\Ast\TagNode;
use SmartyLint\Analysis\TypeInferenceEngine;
use SmartyLint\AstWalkerHelpers;
use SmartyLint\IncludeParser;
use SmartyLint\IssueCollector;

final class IncludeParameterWalker implements NodeWalker
{
    private IncludeParser $includeParser;

    /** @var array<string,bool> */
    private array $dependencies = [];

    public function __construct(IncludeParser $includeParser)
    {
        $this->includeParser = $includeParser;
    }

    /** @var array<int,array<string,string>> */
    private array $typesAtNodes = [];

    /** @param array<int,array<string,string>> $typesAtNodes */
    public function reset(array $typesAtNodes = []): void
    {
        $this->typesAtNodes = $typesAtNodes;
        $this->dependencies = [];
    }

    /** @return list<string> */
    public function getDependencies(): array
    {
        return array_keys($this->dependencies);
    }

    public function onNode(Node $node, string $path, IssueCollector $issues): void
    {
        $tag = $node instanceof TagNode ? $node : null;

        if ($tag !== null && strtolower($tag->name) === 'include') {
            $this->checkInclude($tag, $path, $issues);
        }
    }

    private function checkInclude(TagNode $tag, string $currentPath, IssueCollector $issues): void
    {
        $lookup = $this->includeParser->resolveTag($tag, dirname($currentPath));
        $includeFile = $lookup['literal'];
        $includePath = $lookup['targetPath'];
        if ($includePath === null) {
            return;
        }

        $provided = [];
        foreach ($tag->arguments as $argument) {
            $argName = $argument->name;
            if ($argName !== null && !AstWalkerHelpers::isIncludeControl($argName)) {
                $provided[$argName] = $argument;
            }
        }

        $this->dependencies[$includePath] = true;

        $result = $this->includeParser->parse($includePath);
        if ($result === null) {
            return;
        }

        $missing = [];
        $declarations = [];
        foreach (AstWalkerHelpers::parameters($result) as $name => $parameter) {
            $root = explode('.', $name)[0];
            if (AstWalkerHelpers::isIncludeControl($root)) {
                continue;
            }
            $location = [
                'path' => $includePath,
                'line' => $parameter['line'],
                'col' => $parameter['col'],
                'message' => "Parameter '{$name}' declared here.",
            ];
            $argument = $provided[$root] ?? null;
            if ($argument === null) {
                $missing[] = $name;
                $declarations[] = $location;
                continue;
            }

            $expected = TypeInferenceEngine::normalizeType($parameter['type']);
            if ($name !== $root || $expected === TypeInferenceEngine::TYPE_UNKNOWN) {
                continue;
            }
            $types = $this->typesAtNodes[spl_object_id($argument->value)] ?? [];
            $actual = TypeInferenceEngine::expressionType($argument->value, $types);
            // PHP widens int to float, even in strict mode.
            $widens = $expected === TypeInferenceEngine::TYPE_FLOAT && $actual === TypeInferenceEngine::TYPE_INT;
            if ($actual !== TypeInferenceEngine::TYPE_UNKNOWN && $actual !== $expected && !$widens) {
                $issues->add(
                    $currentPath,
                    $argument->span->start->line,
                    $argument->span->start->column,
                    'WARNING',
                    "Argument '{$name}' for '{$includeFile}' expects {$expected}, received {$actual}.",
                    'include.typeMismatch',
                    [$location],
                );
            }
        }

        if ($missing !== []) {
            $issues->add(
                $currentPath,
                $tag->span->start->line,
                $tag->span->start->column,
                'WARNING',
                "Include '{$includeFile}' is missing required parameters: " . implode(', ', $missing),
                'include.missingParameter',
                $declarations,
            );
        }
    }
}
