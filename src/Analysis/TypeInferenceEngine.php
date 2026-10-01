<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyAst\Ast\BinaryExpressionNode;
use SmartyAst\Ast\BlockTagNode;
use SmartyAst\Ast\VariableExpressionNode;
use SmartyAst\Ast\ArrayExpressionNode;
use SmartyAst\Ast\CommentNode;
use SmartyAst\Ast\ExpressionNode;
use SmartyAst\Ast\LiteralExpressionNode;
use SmartyAst\Ast\Node;
use SmartyAst\Ast\TagNode;
use SmartyAst\ParseResult;

/**
 * Infers variable types for a single template by walking the AST once.
 * Returns a map of variable name (without $) → type string.
 *
 * Type vocabulary: 'string', 'int', 'float', 'bool', 'array', 'unknown'
 */
final class TypeInferenceEngine
{
    public const TYPE_STRING  = 'string';
    public const TYPE_INT     = 'int';
    public const TYPE_FLOAT   = 'float';
    public const TYPE_BOOL    = 'bool';
    public const TYPE_ARRAY   = 'array';
    public const TYPE_UNKNOWN = 'unknown';

    /** @var array<int, array<string, string>> Types available before each expression. */
    private array $typesAtNodes = [];
    private bool $seenComment = false;

    /** @return array<string, string> Types known at the end of the template. */
    public function infer(ParseResult $result): array
    {
        $types = [];
        $this->typesAtNodes = [];
        $this->seenComment = false;
        $this->walkNode($result->ast, $types);
        return $types;
    }

    /** @return array<int, array<string, string>> Indexed by spl_object_id of expressions. */
    public function inferAtNodes(ParseResult $result): array
    {
        $this->infer($result);
        return $this->typesAtNodes;
    }

    /** @param array<string, string> $types */
    private function walkNode(Node $node, array &$types): void
    {
        if ($node instanceof ExpressionNode) {
            $this->typesAtNodes[spl_object_id($node)] = $types;
        }
        if ($node instanceof CommentNode && !$this->seenComment) {
            $this->seenComment = true;
            $this->processCommentAnnotations($node, $types);
        }
        if ($node instanceof BlockTagNode) {
            $this->walkBlock($node, $types);
            return;
        }
        foreach ($node->children() as $child) {
            $this->walkNode($child, $types);
        }
        // Assignments take effect after evaluating their values.
        if ($node instanceof TagNode && in_array(strtolower($node->name), ['assign', 'append'], true)) {
            $this->processAssignTag($node, $types);
        }
        if ($node instanceof BinaryExpressionNode && $node->operator === '=' && $node->left instanceof VariableExpressionNode) {
            $types[$node->left->name] = $this->inferExpressionType($node->right);
        }
    }

    /** @param array<string, string> $types */
    private function walkBlock(BlockTagNode $block, array &$types): void
    {
        $name = strtolower($block->openTag->name);
        if ($name === 'function') {
            // Definitions are not executed here; caller-supplied values are unknown.
            $local = [];
            foreach ($block->children as $child) {
                $this->walkNode($child, $local);
            }
            return;
        }
        $loop = in_array($name, ['foreach', 'for', 'while', 'section'], true);
        if ($loop) {
            // An assignment in a later iteration may change an earlier use.
            $this->forgetAssignments($block, $types);
            if ($name === 'foreach') {
                foreach (['item', 'key'] as $argument) {
                    $value = $block->openTag->findArgument($argument)?->value;
                    $variable = $value instanceof VariableExpressionNode ? $value->name
                        : ($value instanceof LiteralExpressionNode ? $value->asString() : null);
                    if ($variable !== null) {
                        $types[$variable] = self::TYPE_UNKNOWN;
                    }
                }
            }
        }
        $this->walkNode($block->openTag, $types);
        $body = $types;
        foreach ($block->children as $child) {
            $this->walkNode($child, $body);
        }
        if ($name === 'if' || $loop) {
            $outcomes = [$body];
            $hasElse = false;
            foreach ($block->elseBranches as $branch) {
                $branchTypes = $types;
                $this->walkNode($branch, $branchTypes);
                $outcomes[] = $branchTypes;
                $hasElse = $hasElse || strtolower($branch->name) === 'else';
            }
            if (!$hasElse || $loop) {
                $outcomes[] = $types;
            }
            $types = $this->mergeTypes($outcomes);
        } else {
            $types = $body;
        }
        if ($name === 'capture') {
            foreach ($block->openTag->arguments as $argument) {
                if ($argument->name === 'assign' && $argument->value instanceof LiteralExpressionNode && is_string($argument->value->value)) {
                    $types[$argument->value->value] = self::TYPE_STRING;
                }
            }
        }
    }

    /** @param list<array<string, string>> $outcomes
     *  @return array<string, string>
     */
    private function mergeTypes(array $outcomes): array
    {
        $merged = [];
        foreach ($outcomes as $outcome) {
            foreach ($outcome as $name => $type) {
                $merged[$name] = $type;
                foreach ($outcomes as $other) {
                    if (($other[$name] ?? self::TYPE_UNKNOWN) !== $type) {
                        $merged[$name] = self::TYPE_UNKNOWN;
                        break;
                    }
                }
            }
        }
        return $merged;
    }

    /** @param array<string, string> $types */
    private function forgetAssignments(Node $node, array &$types): void
    {
        if ($node instanceof TagNode && in_array(strtolower($node->name), ['assign', 'append'], true)) {
            $assigned = [];
            $this->processAssignTag($node, $assigned);
            foreach ($assigned as $name => $_type) {
                $types[$name] = self::TYPE_UNKNOWN;
            }
        }
        if ($node instanceof BinaryExpressionNode && $node->operator === '=' && $node->left instanceof VariableExpressionNode) {
            $types[$node->left->name] = self::TYPE_UNKNOWN;
        }
        foreach ($node->children() as $child) {
            $this->forgetAssignments($child, $types);
        }
    }

    private function processAssignTag(TagNode $tag, array &$types): void
    {
        $varName   = null;
        $valueExpr = null;

        foreach ($tag->arguments as $arg) {
            $name = $arg->name !== null ? strtolower($arg->name) : null;
            if ($name === 'var') {
                $varName = $arg->value instanceof LiteralExpressionNode && is_string($arg->value->value)
                    ? $arg->value->value
                    : null;
            } elseif ($name === 'value') {
                $valueExpr = $arg->value;
            } elseif ($name !== null && !in_array($name, ['scope', 'index', 'nocache'], true)) {
                // {assign $x = ...} is normalized to a named argument x.
                $varName = $arg->name;
                $valueExpr = $arg->value;
            } elseif ($name === null && $varName === null && $arg->value instanceof LiteralExpressionNode) {
                $varName = $arg->value->asString();
            } elseif ($name === null && $valueExpr === null) {
                $valueExpr = $arg->value;
            }
        }

        if ($varName === null || $valueExpr === null) {
            return;
        }

        $types[$varName] = strtolower($tag->name) === 'append' ? self::TYPE_ARRAY : $this->inferExpressionType($valueExpr);
    }

    private function inferExpressionType(ExpressionNode $expr): string
    {
        if ($expr instanceof ArrayExpressionNode) {
            return self::TYPE_ARRAY;
        }

        if ($expr instanceof LiteralExpressionNode) {
            return match (true) {
                is_string($expr->value)  => self::TYPE_STRING,
                is_int($expr->value)     => self::TYPE_INT,
                is_float($expr->value)   => self::TYPE_FLOAT,
                is_bool($expr->value)    => self::TYPE_BOOL,
                default                  => self::TYPE_UNKNOWN,
            };
        }

        return self::TYPE_UNKNOWN;
    }

    /** @param array<string, string> &$types */
    private function processCommentAnnotations(CommentNode $comment, array &$types): void
    {
        foreach ($comment->annotations as $annotation) {
            if ($annotation->name !== 'param') {
                continue;
            }
            $rawType = strtolower((string) ($annotation->data['type'] ?? ''));
            $varName = (string) ($annotation->data['name'] ?? '');
            if ($varName !== '' && $rawType !== '') {
                $types[$varName] = $this->normalizeType($rawType);
            }
        }
    }

    private function normalizeType(string $type): string
    {
        return match ($type) {
            'integer'         => self::TYPE_INT,
            'double'          => self::TYPE_FLOAT,
            'boolean'         => self::TYPE_BOOL,
            'string'          => self::TYPE_STRING,
            'int'             => self::TYPE_INT,
            'float'           => self::TYPE_FLOAT,
            'bool'            => self::TYPE_BOOL,
            'array'           => self::TYPE_ARRAY,
            default           => self::TYPE_UNKNOWN,
        };
    }
}
