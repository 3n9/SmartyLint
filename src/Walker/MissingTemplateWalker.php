<?php

declare(strict_types=1);

namespace SmartyLint\Walker;

use SmartyAst\Ast\Node;
use SmartyAst\Ast\TagNode;
use SmartyLint\IncludeParser;
use SmartyLint\IssueCollector;

final class MissingTemplateWalker implements NodeWalker
{
    public function __construct(private readonly IncludeParser $parser)
    {
    }

    public function onNode(Node $node, string $path, IssueCollector $issues): void
    {
        if (!$node instanceof TagNode || !in_array(strtolower($node->name), ['include', 'extends'], true)) {
            return;
        }
        $lookup = $this->parser->resolveTag($node, dirname($path));
        if ($lookup['targetPath'] !== null || $lookup['tried'] === []) {
            return;
        }

        $message = "Cannot resolve '{$lookup['literal']}'. Tried " . implode(', ', $lookup['tried']) . '.';
        if ($lookup['reason'] === 'no-template-root') {
            $message .= ' No template root configured. Use --template-root to search another directory.';
        }
        $issues->add($path, $node->span->start->line, $node->span->start->column, 'WARNING', $message, 'template.missing');
    }
}
