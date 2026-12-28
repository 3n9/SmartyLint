<?php

declare(strict_types=1);

namespace SmartyLint;

use SmartyAst\Ast\Node;
use SmartyAst\Parser\SmartyParser;
use SmartyLint\Analysis\TypeInferenceEngine;
use SmartyLint\Analysis\UnknownBlockOverrideAnalyzer;
use SmartyLint\Walker\ComplexExpressionWalker;
use SmartyLint\Walker\BlockStructureWalker;
use SmartyLint\Walker\DeepNestingWalker;
use SmartyLint\Walker\DeprecatedTagWalker;
use SmartyLint\Walker\DuplicateBlockNameWalker;
use SmartyLint\Walker\EmptyBlockWalker;
use SmartyLint\Walker\ExitAwareNodeWalker;
use SmartyLint\Walker\IncludeParameterWalker;
use SmartyLint\Walker\MissingTemplateWalker;
use SmartyLint\Walker\NodeWalker;
use SmartyLint\Walker\ModifierTypeMismatchWalker;
use SmartyLint\Walker\RelativePathWalker;
use SmartyLint\Walker\UnusedAssignWalker;
use SmartyLint\Walker\UnusedCaptureWalker;
use SmartyLint\Walker\SuperglobalAccessWalker;
use SmartyLint\Walker\UnescapedVariableWalker;

final class Linter
{
    private SmartyParser $parser;
    private ?LintCache $cache;
    private string $configFingerprint;
    private IncludeParser $includeParser;
    private IncludeParameterWalker $includeParameterWalker;
    private UnusedCaptureWalker $unusedCaptureWalker;
    private DeepNestingWalker $deepNestingWalker;
    private DuplicateBlockNameWalker $duplicateBlockNameWalker;
    private UnusedAssignWalker $unusedAssignWalker;
    private IncludeCycleDetector $includeCycleDetector;
    private TypeInferenceEngine $typeInferenceEngine;
    private bool $modifierTypeMismatchEnabled;
    private ?UnknownBlockOverrideAnalyzer $blockOverrides;
    /** @var list<NodeWalker> */
    private array $walkers;

    public function __construct(?SmartyParser $parser = null, ?LintCache $cache = null, ?LintConfig $config = null)
    {
        $config ??= new LintConfig();
        $this->parser = $parser ?? new SmartyParser();
        $this->cache = $cache;
        $this->configFingerprint = $config->fingerprint();
        $includeParser = new IncludeParser($this->parser, $config->templateRoot);
        $this->includeParser = $includeParser;
        $this->includeParameterWalker = new IncludeParameterWalker($includeParser);
        $this->unusedCaptureWalker = new UnusedCaptureWalker();
        $this->deepNestingWalker = new DeepNestingWalker($config->maxNestingDepth);
        $this->duplicateBlockNameWalker = new DuplicateBlockNameWalker();
        $this->unusedAssignWalker = new UnusedAssignWalker();
        $this->includeCycleDetector = new IncludeCycleDetector($includeParser);
        $this->typeInferenceEngine = new TypeInferenceEngine();

        $disabled = array_map('strtolower', $config->disabledRules);
        $strict   = array_map('strtolower', $config->strictRules);

        // ModifierTypeMismatchWalker is per-file (needs a fresh type map each time).
        // Track whether it's enabled so lintFile() can instantiate it when needed.
        $this->modifierTypeMismatchEnabled = !in_array('modifiertypemismatch', $disabled, true);

        $this->blockOverrides = in_array('unknownblockoverride', $disabled, true)
            ? null : new UnknownBlockOverrideAnalyzer($includeParser, in_array('possibleblocktypo', $strict, true));

        $allWalkers = [
            'blockstructure'     => new BlockStructureWalker(),
            'deprecatedtag'      => new DeprecatedTagWalker(),
            'relativepath'       => new RelativePathWalker(),
            'includeparameter'   => $this->includeParameterWalker,
            'unusedcapture'      => $this->unusedCaptureWalker,
            'emptyblock'         => new EmptyBlockWalker(),
            'deepnesting'        => $this->deepNestingWalker,
            'duplicateblockname' => $this->duplicateBlockNameWalker,
            'unusedassign'       => $this->unusedAssignWalker,
            'superglobalaccess'  => new SuperglobalAccessWalker(),
            'complexexpression'  => new ComplexExpressionWalker($config->maxModifierChain, $config->maxConditionOperands),
        ];

        // Strict (opt-in) walkers — only added when explicitly enabled.
        $strictWalkers = [
            'missingtemplate'    => new MissingTemplateWalker($includeParser),
            'unescapedvariable'  => new UnescapedVariableWalker(),
        ];

        $this->walkers = [];
        foreach ($allWalkers as $key => $walker) {
            if (!in_array($key, $disabled, true)) {
                $this->walkers[] = $walker;
            }
        }
        foreach ($strictWalkers as $key => $walker) {
            if (in_array($key, $strict, true)) {
                $this->walkers[] = $walker;
            }
        }
    }

    /** @return list<Issue> */
    public function lintFile(string $path): array
    {
        $normalizedPath = realpath($path) ?: $path;
        if ($this->cache !== null) {
            $cached = $this->cache->getIssues($normalizedPath, $this->configFingerprint);
            if ($cached !== null) {
                return $cached;
            }
        }

        $collector = new IssueCollector();
        $this->includeParser->resetResolutionDependencies();
        $dependencies = [$normalizedPath];
        $lintedFromAst = false;

        try {
            $result = $this->parser->parseFile($normalizedPath);

            foreach ($result->diagnostics as $diagnostic) {
                $collector->add(
                    $normalizedPath,
                    $diagnostic->span->start->line,
                    $diagnostic->span->start->column,
                    strtoupper($diagnostic->severity->value),
                    sprintf('[%s] %s', $diagnostic->code, $diagnostic->message),
                    $diagnostic->code,
                );
            }

            $this->unusedCaptureWalker->reset();
            $typesAtNodes = $this->modifierTypeMismatchEnabled || in_array($this->includeParameterWalker, $this->walkers, true)
                ? $this->typeInferenceEngine->inferAtNodes($result)
                : [];
            $this->includeParameterWalker->reset($typesAtNodes);
            $this->deepNestingWalker->reset();
            $this->duplicateBlockNameWalker->reset();
            $this->unusedAssignWalker->reset();
            $this->includeCycleDetector->detect($normalizedPath, $result, $collector);

            $this->blockOverrides?->analyze($normalizedPath, $result, $collector);

            // Build per-file walker list: reusable walkers + per-file ModifierTypeMismatchWalker.
            $perFileWalkers = $this->walkers;
            if ($this->modifierTypeMismatchEnabled) {
                $perFileWalkers[] = new ModifierTypeMismatchWalker([], $typesAtNodes);
            }

            $this->walkNode($result->ast, $normalizedPath, $collector, $perFileWalkers);
            $this->unusedCaptureWalker->finalize($normalizedPath, $collector);
            $this->duplicateBlockNameWalker->finalize($normalizedPath, $collector);
            $this->unusedAssignWalker->finalize($normalizedPath, $collector);
            $dependencies = array_merge(
                $dependencies,
                $this->includeParameterWalker->getDependencies(),
                $this->includeCycleDetector->getDependencies(),
                $this->includeParser->getResolutionDependencies(),
            );
            $lintedFromAst = true;
        } catch (\Throwable $e) {
            $collector->add($normalizedPath, 1, 1, 'ERROR', $e->getMessage(), 'lint.failure');
        }

        $issues = $collector->all();
        if ($this->cache !== null) {
            if (!$lintedFromAst) {
                $dependencies = [$normalizedPath];
            }
            $this->cache->putIssues($normalizedPath, $issues, $dependencies, $this->configFingerprint);
        }

        return $issues;
    }

    /** @param list<NodeWalker> $walkers */
    private function walkNode(Node $node, string $path, IssueCollector $collector, array $walkers): void
    {
        foreach ($walkers as $walker) {
            $walker->onNode($node, $path, $collector);
        }

        foreach ($node->children() as $child) {
            $this->walkNode($child, $path, $collector, $walkers);
        }

        foreach ($walkers as $walker) {
            if ($walker instanceof ExitAwareNodeWalker) {
                $walker->onExit($node, $path, $collector);
            }
        }
    }
}
