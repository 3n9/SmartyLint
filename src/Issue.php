<?php

declare(strict_types=1);

namespace SmartyLint;

final class Issue
{
    /** @param list<array{path:string,line:int,col:int,message:string}> $relatedLocations */
    public function __construct(
        public readonly string $path,
        public readonly int $line,
        public readonly int $col,
        public readonly string $severity,
        public readonly string $message,
        public readonly string $ruleId = 'SMARTYLINT001',
        public readonly array $relatedLocations = [],
    ) {
    }

    public function isError(): bool
    {
        return $this->severity === 'ERROR';
    }

    /** @return array{path:string,line:int,col:int,severity:string,message:string,ruleId:string,relatedLocations:list<array{path:string,line:int,col:int,message:string}>} */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'line' => $this->line,
            'col' => $this->col,
            'severity' => $this->severity,
            'message' => $this->message,
            'ruleId' => $this->ruleId,
            'relatedLocations' => $this->relatedLocations,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $related = [];
        foreach (is_array($data['relatedLocations'] ?? null) ? $data['relatedLocations'] : [] as $location) {
            if (isset($location['path'], $location['line'], $location['col'], $location['message'])) {
                $related[] = [
                    'path' => (string) $location['path'],
                    'line' => (int) $location['line'],
                    'col' => (int) $location['col'],
                    'message' => (string) $location['message'],
                ];
            }
        }

        return new self(
            (string) $data['path'],
            (int) $data['line'],
            (int) $data['col'],
            (string) $data['severity'],
            (string) $data['message'],
            (string) ($data['ruleId'] ?? 'SMARTYLINT001'),
            $related,
        );
    }
}
