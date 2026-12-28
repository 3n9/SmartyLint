<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

use SmartyAst\Ast\IdentifierExpressionNode;
use SmartyAst\Ast\LiteralExpressionNode;
use SmartyAst\Ast\TagNode;
use SmartyLint\AstWalkerHelpers;

/** A template or block body, in source order. Only block and include edges matter here. */
final class BlockScope
{
    /** @var list<self|array{path:?string,conditional:bool}> Nested blocks and include sites. */
    public array $entries = [];
    public bool $appendsOrPrepends = false;
    public bool $callsParent = false;
    public bool $callsChild = false;
    public bool $hidden = false;
    public readonly ?string $name;

    public function __construct(
        public readonly string $path,
        public readonly ?TagNode $tag = null,
        public readonly bool $conditional = false,
    ) {
        $this->name = $tag === null ? null : AstWalkerHelpers::blockName($tag);
        if ($tag === null) {
            return;
        }

        $name = $tag->findArgument('name');
        foreach ($tag->arguments as $argument) {
            if ($argument === $name) {
                continue;
            }
            $flag = $argument->name;
            if ($flag !== null && $argument->value instanceof LiteralExpressionNode && !$argument->value->value) {
                continue;
            }
            if ($flag === null && $argument->value instanceof IdentifierExpressionNode) {
                $flag = $argument->value->name;
            }
            switch (strtolower($flag ?? '')) {
                case 'append':
                case 'prepend':
                    $this->appendsOrPrepends = true;
                    break;
                case 'hide':
                    $this->hidden = true;
                    break;
            }
        }
    }

    /** @param list<string> $paths */
    public function recordReads(array $paths): void
    {
        $this->callsParent = $this->callsParent || in_array('smarty.block.parent', $paths, true);
        $this->callsChild = $this->callsChild || in_array('smarty.block.child', $paths, true);
    }
}
