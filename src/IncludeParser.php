<?php

declare(strict_types=1);

namespace SmartyLint;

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
        if ($literal === '' || str_starts_with($literal, '$')) {
            return null;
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
            $this->resolutionDependencies[$candidate] = true;
            clearstatcache(true, $candidate);
            $resolved = realpath($candidate);
            if ($resolved !== false && is_file($resolved)) {
                return $resolved;
            }
        }

        return null;
    }
}
