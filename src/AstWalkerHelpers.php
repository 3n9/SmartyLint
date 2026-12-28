<?php

declare(strict_types=1);

namespace SmartyLint;

use SmartyAst\Ast\CommentNode;
use SmartyAst\Ast\ExpressionNode;
use SmartyAst\Ast\ElseBranchNode;
use SmartyAst\Ast\IdentifierExpressionNode;
use SmartyAst\Ast\LiteralExpressionNode;
use SmartyAst\Ast\Node;
use SmartyAst\Ast\PrintNode;
use SmartyAst\Ast\TagArgumentNode;
use SmartyAst\Ast\TagNode;
use SmartyAst\Ast\TextNode;
use SmartyAst\ParseResult;

final class AstWalkerHelpers
{
    /** @return list<Node> */
    public static function childNodes(Node $node): array
    {
        return $node->children();
    }

    public static function tagName(Node $node): ?string
    {
        if ($node instanceof TagNode) {
            return strtolower($node->name);
        }

        return null;
    }

    /** @return array{int,int} */
    public static function tagStart(Node $node): array
    {
        if ($node instanceof TagNode) {
            return [$node->span->start->line, $node->span->start->column];
        }

        return [$node->span->start->line, $node->span->start->column];
    }

    public static function fileArgNode(TagNode $tag): ?TagArgumentNode
    {
        return $tag->findArgument('file');
    }

    public static function blockName(TagNode $tag): ?string
    {
        $value = $tag->findArgument('name')?->value;
        return match (true) {
            $value instanceof LiteralExpressionNode => $value->asString(),
            $value instanceof IdentifierExpressionNode => $value->name,
            default => null,
        };
    }

    public static function isIncludeControl(string $name): bool
    {
        return in_array(strtolower($name), [
            'file', 'assign', 'scope', 'cache_lifetime', 'compile_id', 'cache_id', 'caching', 'nocache', 'inline',
        ], true);
    }

    /** @return array<string,array{type:string,line:int,col:int}> */
    public static function parameters(ParseResult $result): array
    {
        $parameters = [];
        foreach ($result->ast->children as $node) {
            if ($node instanceof TextNode && trim($node->text) === '') {
                continue;
            }
            if (!$node instanceof CommentNode) {
                break;
            }

            // SmartyAST 1.3 counts annotation lines from the trimmed comment.
            $leading = substr($node->text, 0, strlen($node->text) - strlen(ltrim($node->text)));
            $blankLines = substr_count($leading, "\n");
            foreach ($node->annotations as $annotation) {
                $name = $annotation->data['name'] ?? null;
                if ($annotation->name === 'param' && is_string($name) && $name !== '') {
                    $parameters[$name] = [
                        'type' => (string) ($annotation->data['type'] ?? ''),
                        'line' => $annotation->span->start->line + $blankLines,
                        'col' => $annotation->span->start->column,
                    ];
                }
            }
        }
        return $parameters;
    }

    public static function stringLiteral(ExpressionNode $expression): ?string
    {
        if ($expression instanceof LiteralExpressionNode) {
            return $expression->asString();
        }

        return null;
    }

    /** @return list<string> */
    public static function expressionVariablePaths(ExpressionNode $expression): array
    {
        return $expression->collectVariableNames();
    }

    /** Expressions owned by this node, excluding descendants visited separately.
     * @return list<ExpressionNode>
     */
    public static function nodeExpressions(Node $node): array
    {
        return match (true) {
            $node instanceof PrintNode => [$node->expression],
            $node instanceof TagNode => array_map(static fn ($arg) => $arg->value, $node->arguments),
            $node instanceof ElseBranchNode && $node->condition !== null => [$node->condition],
            default => [],
        };
    }
}
