<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyAst\Ast\BlockTagNode;
use SmartyAst\Ast\Node;
use SmartyAst\Ast\TagNode;
use SmartyAst\ParseResult;
use SmartyLint\AstWalkerHelpers;
use SmartyLint\IncludeParser;

/**
 * Project-wide relationship graph built from a set of already-parsed templates.
 * Reuses the IncludeParser cache so no double-parsing occurs.
 */
final class TemplateGraph
{
    /** @var array<string, list<array{targetPath:string, args:array<string,string|null>, line:int, col:int}>> */
    public array $includes = [];

    /** @var array<string, string> child → parent */
    public array $extends = [];

    /** @var array<string,array{line:int,col:int}> */
    public array $extendsLocations = [];

    /** @var list<array{path:string,kind:string,line:int,col:int,literal:?string,reason:string,tried:list<string>}> */
    public array $unresolved = [];

    /** @var array<string,list<array{name:string,line:int,col:int,nested:bool}>> */
    public array $blockOverrideLocations = [];

    /** @var array<string,BlockScope> Render structure kept separate from the public graph export. */
    public array $blockScopes = [];

    /** @var array<string,true> Ambiguous or unresolved extends declarations. */
    private array $incompleteInheritance = [];

    /** @var array<string,true> Includes unresolved parents. */
    private array $hasParent = [];

    private bool $inheritanceOnly = false;

    /** @var array<string,true>|null */
    private ?array $scanScope = null;

    /** @var array<string,string> */
    public array $parseProblems = [];

    /** @var array<string, list<array{name:string, line:int, col:int}>> */
    public array $blockDefinitions = [];

    /** @var array<string, list<string>> child → list of overridden block names */
    public array $blockOverrides = [];

    /** @var array<string, list<array{name:string, line:int, col:int}>> */
    public array $functionDefinitions = [];

    /** @var array<string, list<string>> */
    public array $functionCalls = [];

    /** @var array<string, list<string>> path → variable paths used */
    public array $variablesUsed = [];

    /** @var array<string, bool> Templates with unresolved dependencies or parse errors. */
    public array $uncertainUsage = [];

    /**
     * @param list<string> $paths Absolute paths to all templates to analyse.
     */
    public static function build(array $paths, IncludeParser $includeParser, bool $restrictToScan = false): self
    {
        // Normalize all paths so keys are consistent with realpath-resolved values.
        $paths = array_values(array_filter(array_map(
            static fn (string $p): string|false => realpath($p),
            $paths,
        )));
        $paths = array_unique($paths);
        sort($paths);
        $graph = new self();

        if ($restrictToScan) {
            $graph->scanScope = array_fill_keys($paths, true);
        }

        // First pass: parse every file and collect everything except shorthand
        // function calls (which require the complete function-definition set).
        foreach ($paths as $path) {
            $result = $includeParser->parse($path);
            if ($result === null) {
                $graph->parseProblems[$path] = 'unreadable';
                continue;
            }
            if ($result->diagnostics !== []) {
                $graph->parseProblems[$path] = 'parser-diagnostics';
            }

            $graph->collectFromAst($path, $result, $includeParser);
        }

        // Second pass: detect shorthand function invocations now that we know
        // all defined function names across the entire project.
        $allFunctionNames = $graph->allDefinedFunctionNames();
        if ($allFunctionNames !== []) {
            foreach ($paths as $path) {
                $result = $includeParser->parse($path);
                if ($result === null) {
                    continue;
                }
                $graph->collectShorthandCalls($path, $result->ast, $allFunctionNames);
            }
        }

        return $graph;
    }

    // ------------------------------------------------------------------
    // First-pass collection
    // ------------------------------------------------------------------

    /**
     * Load the dependencies of a single page. BlockResolution decides which
     * bodies are reachable, so an error in a replaced default stays local.
     */
    public static function inheritance(string $path, ParseResult $result, IncludeParser $parser): ?self
    {
        $graph = new self();
        if ($result->diagnostics !== []) {
            return null;
        }
        $graph->inheritanceOnly = true;
        $pending = [$path];
        $seen = [];
        while ($pending !== []) {
            $current = array_pop($pending);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            $parsed = $current === $path ? $result : $parser->parse($current);
            if ($parsed === null || $parsed->diagnostics !== []) {
                $graph->parseProblems[$current] = $parsed === null ? 'unreadable' : 'parser-diagnostics';
                continue;
            }
            $graph->collectFromAst($current, $parsed, $parser);
            foreach ($graph->includes[$current] as $include) {
                $pending[] = $include['targetPath'];
            }
            if (isset($graph->extends[$current])) {
                $pending[] = $graph->extends[$current];
            }
        }
        return $graph;
    }

    public function hasParent(string $path): bool
    {
        return isset($this->hasParent[$path]);
    }

    public function hasCompleteLayout(string $path): bool
    {
        return isset($this->blockScopes[$path])
            && !isset($this->parseProblems[$path])
            && !isset($this->incompleteInheritance[$path]);
    }

    private function collectFromAst(string $path, ParseResult $result, IncludeParser $includeParser): void
    {
        $this->includes[$path] = [];
        $this->blockDefinitions[$path] = [];
        $this->blockOverrides[$path] = [];
        $this->blockOverrideLocations[$path] = [];
        $this->functionDefinitions[$path] = [];
        $this->functionCalls[$path] = [];
        $this->variablesUsed[$path] = [];
        $this->uncertainUsage[$path] = $result->diagnostics !== [];
        $scope = $this->blockScopes[$path] = new BlockScope($path);
        $this->walkNode($path, $result->ast, $includeParser, $scope);
        if (isset($this->hasParent[$path])) {
            $this->blockOverrides[$path] = array_column($this->blockOverrideLocations[$path], 'name');
        } else {
            foreach ($this->blockOverrideLocations[$path] as $block) {
                unset($block['nested']);
                $this->blockDefinitions[$path][] = $block;
            }
            $this->blockOverrideLocations[$path] = [];
        }
    }

    private function walkNode(
        string $path,
        Node $node,
        IncludeParser $includeParser,
        BlockScope $scope,
        bool $conditional = false,
    ): void {
        $container = $node instanceof BlockTagNode ? strtolower($node->openTag->name) : null;
        if ($container === 'block') {
            $body = new BlockScope($path, $node->openTag, $conditional);
            $this->processBlock($body, $scope->tag !== null);
            $scope->entries[] = $body;
            $scope = $body;
        } elseif (in_array($container, ['if', 'foreach', 'for', 'section', 'while'], true)) {
            $conditional = true;
        }
        if ($node instanceof TagNode) {
            $name = strtolower($node->name);
            if ($name === 'extends' || $name === 'include') {
                $this->processReference($path, $node, $includeParser, $scope, $conditional);
            } elseif (!$this->inheritanceOnly) {
                match ($name) {
                    'function' => $this->processFunction($path, $node),
                    'call' => $this->processCall($path, $node),
                    default => null,
                };
            }
        }

        if (!$this->inheritanceOnly || $scope->tag !== null) {
            foreach (AstWalkerHelpers::nodeExpressions($node) as $expression) {
                $reads = AstWalkerHelpers::expressionVariablePaths($expression);
                $scope->recordReads($reads);
                if (!$this->inheritanceOnly) {
                    array_push($this->variablesUsed[$path], ...$reads);
                }
            }
        }
        foreach ($node->children() as $child) {
            $this->walkNode($path, $child, $includeParser, $scope, $conditional);
        }
    }

    private function processReference(
        string $path,
        TagNode $tag,
        IncludeParser $includeParser,
        BlockScope $scope,
        bool $conditional,
    ): void {
        $kind = strtolower($tag->name);
        if ($kind === 'extends') {
            $this->hasParent[$path] = true;
        }
        $position = ['line' => $tag->span->start->line, 'col' => $tag->span->start->column];
        $lookup = $includeParser->resolveTag($tag, dirname($path));
        $targetPath = $lookup['targetPath'];
        if ($targetPath !== null && $this->scanScope !== null && !isset($this->scanScope[$targetPath])) {
            $targetPath = null;
            $lookup['reason'] = 'outside-scan';
        }
        if ($kind === 'include') {
            $scope->entries[] = ['path' => $targetPath, 'conditional' => $conditional];
        }
        if ($targetPath === null) {
            $this->uncertainUsage[$path] = true;
            if ($kind === 'extends') {
                $this->incompleteInheritance[$path] = true;
            }
            $this->unresolved[] = [
                'path' => $path,
                'kind' => $kind,
                'literal' => $lookup['literal'],
                'reason' => $lookup['reason'],
                'tried' => $lookup['tried'],
            ] + $position;
            return;
        }

        if ($kind === 'extends') {
            if (isset($this->extends[$path])) {
                $this->incompleteInheritance[$path] = true;
            }
            $this->extends[$path] = $targetPath;
            $this->extendsLocations[$path] = $position;
            return;
        }

        $args = [];
        foreach ($tag->arguments as $arg) {
            if ($arg->name !== null && !AstWalkerHelpers::isIncludeControl($arg->name)) {
                $args[$arg->name] = AstWalkerHelpers::stringLiteral($arg->value);
            }
        }
        $this->includes[$path][] = ['targetPath' => $targetPath, 'args' => $args] + $position;
    }

    /** Whether a variable may be consumed here or by an inherited dependency.
     * Unknown templates are conservative: they may read any variable.
     * @param array<string, true> $visited
     */
    public function mayUseVariable(string $path, string $name, array $visited = []): bool
    {
        if (isset($visited[$path])) {
            return false;
        }
        $visited[$path] = true;
        if (!isset($this->variablesUsed[$path]) || ($this->uncertainUsage[$path] ?? false)) {
            return true;
        }
        foreach ($this->variablesUsed[$path] as $used) {
            if (explode('.', $used)[0] === $name) {
                return true;
            }
        }
        foreach ($this->includes[$path] ?? [] as $edge) {
            // An explicit argument shadows the inherited value. References in
            // that argument's expression were already collected in this file.
            if (!array_key_exists($name, $edge['args']) && $this->mayUseVariable($edge['targetPath'], $name, $visited)) {
                return true;
            }
        }
        return isset($this->extends[$path]) && $this->mayUseVariable($this->extends[$path], $name, $visited);
    }

    private function processBlock(BlockScope $body, bool $nested): void
    {
        $name = $body->name;
        if ($name === null || $name === '') {
            return;
        }

        $this->blockOverrideLocations[$body->path][] = [
            'name' => $name,
            'line' => $body->tag->span->start->line,
            'col' => $body->tag->span->start->column,
            'nested' => $nested,
        ];
    }

    private function processFunction(string $path, TagNode $tag): void
    {
        $nameArg = null;
        foreach ($tag->arguments as $arg) {
            $argName = $arg->name !== null ? strtolower($arg->name) : null;
            if ($argName === 'name') {
                $nameArg = $arg;
                break;
            }
        }

        $funcName = $nameArg !== null ? AstWalkerHelpers::stringLiteral($nameArg->value) : null;
        if ($funcName === null || $funcName === '') {
            return;
        }

        $this->functionDefinitions[$path][] = [
            'name' => $funcName,
            'line' => $tag->span->start->line,
            'col'  => $tag->span->start->column,
        ];
    }

    private function processCall(string $path, TagNode $tag): void
    {
        $nameArg = null;
        foreach ($tag->arguments as $arg) {
            $argName = $arg->name !== null ? strtolower($arg->name) : null;
            if ($argName === 'name') {
                $nameArg = $arg;
                break;
            }
        }

        $funcName = $nameArg !== null ? AstWalkerHelpers::stringLiteral($nameArg->value) : null;
        if ($funcName !== null && $funcName !== '') {
            $this->functionCalls[$path][] = $funcName;
        }
    }

    // ------------------------------------------------------------------
    // Second pass: shorthand function calls
    // ------------------------------------------------------------------

    /** @param array<string,true> $knownNames */
    private function collectShorthandCalls(string $path, Node $node, array $knownNames): void
    {
        if ($node instanceof TagNode) {
            $tagName = strtolower($node->name);
            // Exclude the definition tag itself.
            if ($tagName !== 'function' && isset($knownNames[$tagName])) {
                $this->functionCalls[$path][] = $tagName;
            }
        }

        foreach ($node->children() as $child) {
            $this->collectShorthandCalls($path, $child, $knownNames);
        }
    }

    // ------------------------------------------------------------------
    // New public methods
    // ------------------------------------------------------------------

    /** @return array<string,true> */
    private function allDefinedFunctionNames(): array
    {
        $names = [];
        foreach ($this->functionDefinitions as $defs) {
            foreach ($defs as $def) {
                $names[$def['name']] = true;
            }
        }
        return $names;
    }

    /**
     * Returns all template paths that transitively include or extend $path.
     * Result is sorted for deterministic output. Does not include $path itself.
     *
     * @return list<string>
     */
    public function getDependents(string $path): array
    {
        return array_column($this->relationships($path, true), 'path');
    }

    /** @return list<string> */
    public function getDependencies(string $path): array
    {
        return array_column($this->relationships($path), 'path');
    }

    /**
     * One shortest route per reachable template. The edge always points in
     * source order, even when following references backwards to callers.
     * @return list<array{path:string,depth:int,kind:string,source:string,targetPath:string,line:int,col:int}>
     */
    public function relationships(string $path, bool $reverse = false): array
    {
        $edges = [];
        foreach ($this->includes as $source => $includes) {
            foreach ($includes as $include) {
                unset($include['args']);
                $edges[$reverse ? $include['targetPath'] : $source][] = [
                    'source' => $source, 'kind' => 'include',
                ] + $include;
            }
        }
        foreach ($this->extends as $source => $parent) {
            $edges[$reverse ? $parent : $source][] = [
                'source' => $source, 'targetPath' => $parent, 'kind' => 'extends',
            ] + $this->extendsLocations[$source];
        }

        $seen = [$path => true];
        $queue = [[$path, 0]];
        $results = [];
        for ($i = 0; isset($queue[$i]); $i++) {
            [$current, $depth] = $queue[$i];
            foreach ($edges[$current] ?? [] as $edge) {
                $next = $reverse ? $edge['source'] : $edge['targetPath'];
                if (isset($seen[$next])) {
                    continue;
                }
                $seen[$next] = true;
                $results[$next] = ['path' => $next, 'depth' => $depth + 1] + $edge;
                $queue[] = [$next, $depth + 1];
            }
        }
        ksort($results, SORT_STRING);
        return array_values($results);
    }

    /**
     * Serializes the full graph as JSON for external consumers.
     * Omits variablesUsed (too verbose).
     */
    public function toJson(int $flags = 0): string
    {
        $includesData = [];
        foreach ($this->includes as $source => $targets) {
            $includesData[$source] = array_map(static fn (array $t) => [
                'targetPath' => $t['targetPath'],
                'line'       => $t['line'],
                'col'        => $t['col'],
            ], $targets);
        }

        // Cast path-keyed maps so they stay JSON objects when empty.
        $data = [
            'includes'            => (object) $includesData,
            'extends'             => (object) $this->extends,
            'extendsLocations'    => (object) $this->extendsLocations,
            'unresolved'          => $this->unresolved,
            'parseProblems'       => (object) $this->parseProblems,
            'blockOverrideLocations' => (object) $this->blockOverrideLocations,
            'blockDefinitions'    => (object) $this->blockDefinitions,
            'blockOverrides'      => (object) $this->blockOverrides,
            'functionDefinitions' => (object) $this->functionDefinitions,
            'functionCalls'       => (object) $this->functionCalls,
        ];

        return json_encode($data, JSON_THROW_ON_ERROR | $flags);
    }
}
