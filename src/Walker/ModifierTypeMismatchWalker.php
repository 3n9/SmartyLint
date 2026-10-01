<?php

declare(strict_types=1);

namespace SmartyLint\Walker;

use SmartyAst\Ast\LiteralExpressionNode;
use SmartyAst\Ast\ModifierChainExpressionNode;
use SmartyAst\Ast\Node;
use SmartyAst\Ast\VariableExpressionNode;
use SmartyLint\IssueCollector;

/**
 * Warns when a modifier is used on a base expression whose inferred type
 * does not match the modifier's expected input type.
 *
 * This walker is per-file: instantiate it fresh for each file using the
 * TypeInferenceEngine output, then include it alongside the reusable walkers.
 * It cannot be added to Linter's $allWalkers because the type map is file-specific.
 * The rule key 'modifiertypemismatch' can still be disabled via disabledRules.
 */
final class ModifierTypeMismatchWalker implements NodeWalker
{
    /** Expected input type per modifier name. */
    private const MODIFIER_EXPECTS = [
        'truncate'    => 'string',
        'upper'       => 'string',
        'lower'       => 'string',
        'nl2br'       => 'string',
        'strip'       => 'string',
        'strip_tags'  => 'string',
        'wordwrap'    => 'string',
        'escape'      => 'string',
        'date_format' => 'string',
        'count'       => 'array',
        'implode'     => 'array',
        'join'        => 'array',
        'count_words' => 'string',
    ];

    /**
     * @param array<string, string> $typeMap  variable name (without $) → inferred type
     */
    public function __construct(private readonly array $typeMap, private readonly ?array $typesAtNodes = null)
    {
    }

    public function onNode(Node $node, string $path, IssueCollector $issues): void
    {
        if ($node instanceof ModifierChainExpressionNode) {
            $types = $this->typesAtNodes === null ? $this->typeMap : ($this->typesAtNodes[spl_object_id($node)] ?? []);
            $this->checkChain($node, $path, $issues, $types);
        }
    }

    private function checkChain(ModifierChainExpressionNode $chain, string $path, IssueCollector $issues, array $types): void
    {
        $baseType = $this->resolveBaseType($chain, $types);
        if ($baseType === 'unknown') {
            return;
        }

        foreach ($chain->modifiers as $modifier) {
            $modifierName = strtolower($modifier->name);
            if (!isset(self::MODIFIER_EXPECTS[$modifierName])) {
                continue;
            }
            $expected = self::MODIFIER_EXPECTS[$modifierName];

            // date_format accepts both string and int timestamps.
            if ($modifierName === 'date_format' && $baseType === 'int') {
                continue;
            }

            if ($baseType !== $expected) {
                $issues->add(
                    $path,
                    $chain->span->start->line,
                    $chain->span->start->column,
                    'WARNING',
                    "Modifier |{$modifierName} expects {$expected} but base expression is inferred as {$baseType}.",
                );
            }
        }
    }

    private function resolveBaseType(ModifierChainExpressionNode $chain, array $types): string
    {
        $base = $chain->base;

        if ($base instanceof VariableExpressionNode) {
            return $types[$base->name] ?? 'unknown';
        }

        if ($base instanceof LiteralExpressionNode) {
            return match (true) {
                is_string($base->value) => 'string',
                is_int($base->value)    => 'int',
                is_float($base->value)  => 'float',
                is_bool($base->value)   => 'bool',
                default                 => 'unknown',
            };
        }

        return 'unknown';
    }
}
