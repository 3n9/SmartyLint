<?php

declare(strict_types=1);

namespace SmartyLint;

/** Configuration names can control several diagnostic IDs. */
final class RuleCatalog
{
    /** @var array<string,array{string,array<string,string>}> */
    private const RULES = [
        'BlockStructure' => ['default', [
            'block.unclosed' => 'Close the block with a matching end tag.',
            'block.misaligned' => 'Align the branch or closing tag with the opening tag.',
            'block.duplicateElse' => 'Keep only one {else} per {if}.',
            'block.elseCondition' => 'Use {elseif} for a branch with a condition.',
            'block.elseifAfterElse' => 'Move the {elseif} branch before {else}.',
        ]],
        'DeprecatedTag' => ['default', [
            'tag.deprecated' => 'Replace deprecated {php} and {insert} tags.',
        ]],
        'RelativePath' => ['default', [
            'template.relativePath' => 'Resolve template paths from the template root instead of using ./ or ../.',
        ]],
        'IncludeParameter' => ['default', [
            'include.missingParameter' => 'Pass the required @param argument to the included template.',
            'include.typeMismatch' => 'Match the passed value to the type declared by @param.',
        ]],
        'UnusedCapture' => ['default', [
            'variable.unusedCapture' => 'Check whether the template reads the captured output.',
        ]],
        'EmptyBlock' => ['default', [
            'block.empty' => 'Check whether the empty block is intentional.',
        ]],
        'DeepNesting' => ['default', [
            'block.deepNesting' => 'Reduce block nesting or adjust maxNestingDepth.',
        ]],
        'DuplicateBlockName' => ['default', [
            'block.duplicateName' => 'Check repeated block declarations in the same template.',
        ]],
        'UnusedAssign' => ['default', [
            'variable.unusedAssign' => 'The template never reads this assignment. Check included templates before removing it.',
        ]],
        'SuperglobalAccess' => ['default', [
            'variable.superglobalAccess' => 'Pass request or environment data to the template explicitly.',
        ]],
        'ComplexExpression' => ['default', [
            'expression.modifierChain' => 'Simplify the modifier chain or adjust maxModifierChain.',
            'expression.conditionOperands' => 'Split the condition or adjust maxConditionOperands.',
        ]],
        'ModifierTypeMismatch' => ['default', [
            'modifier.typeMismatch' => 'Check the inferred input type against the modifier requirements.',
        ]],
        'UnknownBlockOverride' => ['default', [
            'block.unknownOverride' => 'Check the spelling and reachability of the block in the inherited layout.',
        ]],
        'PossibleBlockTypo' => ['opt-in', [
            'block.possibleTypo' => 'Review the suggested block name when layout coverage is incomplete. Requires UnknownBlockOverride.',
        ]],
        'MissingTemplate' => ['opt-in', [
            'template.missing' => 'Check the literal include or parent path and the configured template root.',
        ]],
        'UnescapedVariable' => ['opt-in', [
            'variable.unescaped' => 'Check the output context and escape the printed value appropriately.',
        ]],
        'IncludeCycleDetector' => ['always', [
            'template.cycle' => 'Break the circular include or inheritance chain.',
        ]],
        'DeadParameterAnalyzer' => ['project', [
            'include.deadParameter' => 'Check whether the included template or its dependencies read this argument.',
        ]],
        'UnusedBlockAnalyzer' => ['project', [
            'block.neverOverridden' => 'No scanned child overrides this block. Its default content may still render.',
        ]],
        'UnusedFunctionAnalyzer' => ['project', [
            'function.unused' => 'Check whether any scanned template calls this function.',
        ]],
    ];

    /** @return list<string> */
    public static function names(string $mode): array
    {
        return array_keys(array_filter(self::RULES, static fn (array $rule) => $rule[0] === $mode));
    }

    /** @return array{name:string,mode:string}|null */
    public static function lookup(string $value): ?array
    {
        foreach (self::RULES as $name => [$mode]) {
            if (strcasecmp($name, $value) === 0) {
                return compact('name', 'mode');
            }
        }
        return null;
    }

    /** @return array<string,true> Active per-file checks, keyed by lowercase rule name. */
    public static function enabled(LintConfig $config): array
    {
        $disabled = array_map('strtolower', $config->disabledRules);
        $strict = array_map('strtolower', $config->strictRules);
        $enabled = [];
        foreach (self::RULES as $name => [$mode]) {
            $key = strtolower($name);
            if ($mode === 'always'
                || ($mode === 'default' && !in_array($key, $disabled, true))
                || ($mode === 'opt-in' && in_array($key, $strict, true))) {
                $enabled[$key] = true;
            }
        }
        return $enabled;
    }

    /** @return list<array{id:string,name:string,mode:string,description:string}> */
    public static function diagnostics(?string $query = null): array
    {
        $rows = [];
        $choices = array_keys(self::RULES);
        foreach (self::RULES as $name => [$mode, $messages]) {
            foreach ($messages as $id => $description) {
                $choices[] = $id;
                if ($query === null || strcasecmp($query, $name) === 0 || strcasecmp($query, $id) === 0) {
                    $rows[] = compact('id', 'name', 'mode', 'description');
                }
            }
        }
        if ($rows === []) {
            throw new \InvalidArgumentException("Unknown rule '{$query}'." . self::suggest($query, $choices));
        }
        return $rows;
    }

    /** @param list<string> $choices */
    public static function suggest(string $value, array $choices): string
    {
        $best = null;
        $limit = min(3, intdiv(strlen($value) + 1, 3));
        $shortest = $limit + 1;
        foreach ($choices as $choice) {
            if (abs(strlen($value) - strlen($choice)) > $limit) {
                continue;
            }
            $distance = levenshtein(strtolower($value), strtolower($choice));
            if ($distance < $shortest) {
                $shortest = $distance;
                $best = $choice;
            } elseif ($distance === $shortest) {
                $best = null;
            }
        }
        return $best ? " Did you mean '{$best}'?" : '';
    }
}
