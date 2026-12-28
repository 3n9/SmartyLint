<?php

declare(strict_types=1);

namespace SmartyLint;

use SmartyAst\Ast\TagNode;
use SmartyAst\ParseResult;
use SmartyAst\Parser\SmartyParser;

final class IncludeParser
{
    /** @var array<string, ParseResult|null> */
    private array $cache = [];
    /** @var array<string, string|null> */
    private array $fingerprints = [];
    /** @var array<string, true> Paths tried during dependency resolution, including missing files. */
    private array $resolutionDependencies = [];

    public function __construct(
        private readonly SmartyParser $parser,
        private readonly ?string $templateRoot = null,
    ) {
    }

    public function parse(string $absolutePath): ?ParseResult
    {
        clearstatcache(true, $absolutePath);
        $hash = is_file($absolutePath) ? @md5_file($absolutePath) : false;
        $fingerprint = $hash === false ? null : $hash;
        if (array_key_exists($absolutePath, $this->cache) && $this->fingerprints[$absolutePath] === $fingerprint) {
            return $this->cache[$absolutePath];
        }

        try {
            $this->cache[$absolutePath] = $this->parser->parseFile($absolutePath);
        } catch (\Throwable) {
            $this->cache[$absolutePath] = null;
        }

        $this->fingerprints[$absolutePath] = $fingerprint;

        return $this->cache[$absolutePath];
    }

    public function resetResolutionDependencies(): void
    {
        $this->resolutionDependencies = [];
    }

    /** @return list<string> */
    public function getResolutionDependencies(): array
    {
        return array_keys($this->resolutionDependencies);
    }

    public function resolve(string $literal, string $baseDir): ?string
    {
        return $this->lookup($literal, $baseDir)['targetPath'];
    }

    /** @return array{literal:?string,targetPath:?string,reason:?string,tried:list<string>} */
    public function resolveTag(TagNode $tag, string $baseDir): array
    {
        $argument = AstWalkerHelpers::fileArgNode($tag);
        $literal = $argument === null ? null : AstWalkerHelpers::stringLiteral($argument->value);
        return $this->lookup($literal, $baseDir);
    }

    /** @return array{literal:?string,targetPath:?string,reason:?string,tried:list<string>} */
    private function lookup(?string $literal, string $baseDir): array
    {
        $result = ['literal' => $literal, 'targetPath' => null, 'reason' => null, 'tried' => []];
        if ($literal === null || $literal === '' || str_starts_with($literal, '$')) {
            $result['reason'] = 'dynamic';
            return $result;
        }
        if (str_starts_with($literal, 'file:')) {
            $literal = substr($literal, 5);
        } elseif (preg_match('/^[a-zA-Z][a-zA-Z0-9_+.-]*:/', $literal)) {
            $result['reason'] = 'unsupported-resource';
            return $result;
        }
        if ($literal === '' || str_contains($literal, "\0") || str_starts_with($literal, '[')) {
            $result['reason'] = 'unsupported-path';
            return $result;
        }

        // Try templateRoot first (Smarty's template_dir), then relative to caller.
        $candidates = [];
        if ($literal[0] === '/') {
            $candidates[] = $literal;
        } else {
            if ($this->templateRoot !== null) {
                $candidates[] = rtrim($this->templateRoot, '/') . '/' . $literal;
            }
            $candidates[] = $baseDir . '/' . $literal;
        }

        foreach ($candidates as $candidate) {
            $candidate = str_starts_with($candidate, '/') ? $candidate : getcwd() . '/' . $candidate;
            // Collapse redundant ./ segments without resolving symlinks or
            // removing .. segments, which can change the lookup and cache key.
            $candidate = preg_replace('~/(?:\./)+~', '/', $candidate) ?? $candidate;
            if (in_array($candidate, $result['tried'], true)) {
                continue;
            }
            $result['tried'][] = $candidate;
            $this->resolutionDependencies[$candidate] = true;
            clearstatcache(true, $candidate);
            $resolved = realpath($candidate);
            if ($resolved !== false && is_file($resolved)) {
                $result['targetPath'] = $resolved;
                return $result;
            }
        }

        $result['reason'] = $this->templateRoot === null && $literal[0] !== '/' ? 'no-template-root' : 'missing';
        return $result;
    }
}
