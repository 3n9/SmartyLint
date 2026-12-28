<?php

declare(strict_types=1);

namespace SmartyLint;

final class IssueCollector
{
    /** @var list<Issue> */
    private array $issues = [];

    /** @param list<array{path:string,line:int,col:int,message:string}> $relatedLocations */
    public function add(
        string $path,
        int $line,
        int $col,
        string $severity,
        string $message,
        string $ruleId = 'SMARTYLINT001',
        array $relatedLocations = [],
    ): void {
        $this->issues[] = new Issue($path, $line, $col, strtoupper($severity), $message, $ruleId, $relatedLocations);
    }

    /** @return list<Issue> */
    public function all(): array
    {
        return $this->issues;
    }
}
