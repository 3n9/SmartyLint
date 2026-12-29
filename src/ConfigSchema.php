<?php

declare(strict_types=1);

namespace SmartyLint;

/** Shared constraints for .smartylintrc.json and the editor schema. */
final class ConfigSchema
{
    private const MINIMUMS = [
        'maxNestingDepth' => 1,
        'maxScanDepth' => 0,
        'maxModifierChain' => 1,
        'maxConditionOperands' => 1,
    ];

    private const RULE_LISTS = ['disabledRules' => 'default', 'strictRules' => 'opt-in'];

    public static function read(string $path): LintConfig
    {
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if ($raw === false) {
            throw new \InvalidArgumentException("Cannot read configuration file '{$path}'.");
        }
        try {
            $data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException("{$path}: Invalid JSON. " . $error->getMessage(), previous: $error);
        }
        if (!$data instanceof \stdClass) {
            throw new \InvalidArgumentException("{$path}: Expected a JSON object.");
        }

        $settings = [];
        $errors = [];
        $keys = array_keys(get_object_vars(new LintConfig()));
        foreach ($data as $key => $value) {
            if ($key === '$schema') {
                if (!self::nonEmptyString($value)) {
                    $errors[] = '$schema must be a non-empty string.';
                }
                continue;
            }
            if ($key === 'templateRoot') {
                if ($value !== null && !self::nonEmptyString($value)) {
                    $errors[] = "{$key} must be a non-empty string.";
                    continue;
                }
                if ($value !== null && !preg_match('~^(?:/|[A-Za-z]:[/\\\\]|\\\\\\\\)~', $value)) {
                    $root = dirname($path) . '/' . $value;
                    $value = realpath($root) ?: $root;
                }
            } elseif (isset(self::MINIMUMS[$key])) {
                $minimum = self::MINIMUMS[$key];
                if ($key === 'maxScanDepth' && $value === null) {
                    continue;
                }
                if (!is_int($value) || $value < $minimum) {
                    $errors[] = "{$key} must be an integer >= {$minimum}.";
                    continue;
                }
            } elseif (isset(self::RULE_LISTS[$key]) || $key === 'excludePatterns') {
                if (!is_array($value)) {
                    $errors[] = "{$key} must be an array of strings.";
                    continue;
                }
                foreach ($value as $index => $item) {
                    if (!self::nonEmptyString($item)) {
                        $errors[] = "{$key}[{$index}] must be a non-empty string.";
                    } elseif (isset(self::RULE_LISTS[$key])) {
                        try {
                            $value[$index] = self::ruleName($key, $item);
                        } catch (\InvalidArgumentException $error) {
                            $errors[] = "{$key}[{$index}]: " . $error->getMessage();
                        }
                    }
                }
            } else {
                $errors[] = "Unknown configuration key '{$key}'." . RuleCatalog::suggest($key, $keys);
                continue;
            }
            $settings[$key] = $value;
        }
        if ($errors !== []) {
            throw new \InvalidArgumentException($path . ":\n  " . implode("\n  ", $errors));
        }
        return new LintConfig(...$settings);
    }

    private static function nonEmptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && !str_contains($value, "\0");
    }

    public static function ruleName(string $key, string $value): string
    {
        $mode = self::RULE_LISTS[$key];
        $rule = RuleCatalog::lookup($value);
        if ($rule === null) {
            throw new \InvalidArgumentException("Unknown {$mode} rule '{$value}'." . RuleCatalog::suggest($value, RuleCatalog::names($mode)));
        }
        if ($rule['mode'] === $mode) {
            return $rule['name'];
        }
        $reason = match ($rule['mode']) {
            'default' => 'is enabled by default. Remove it from strictRules or --enable.',
            'opt-in'  => 'is already off by default. Remove it from disabledRules.',
            'always'  => 'always runs and cannot be configured.',
            'project' => 'runs only with --find-unused and cannot be configured individually.',
        };
        throw new \InvalidArgumentException("'{$rule['name']}' {$reason}");
    }

    public static function schema(): array
    {
        $string = ['type' => 'string', 'pattern' => '\S'];
        $properties = [
            '$schema' => $string,
            'templateRoot' => ['type' => ['string', 'null'], 'pattern' => '\S'],
            'excludePatterns' => ['type' => 'array', 'items' => $string],
        ];
        foreach (self::MINIMUMS as $key => $minimum) {
            $type = $key === 'maxScanDepth' ? ['integer', 'null'] : 'integer';
            $properties[$key] = ['type' => $type, 'minimum' => $minimum];
        }
        foreach (self::RULE_LISTS as $key => $mode) {
            $names = RuleCatalog::names($mode);
            // JSON Schema patterns have no portable case-insensitive flag.
            $pattern = preg_replace_callback('/[a-z]/i', static fn ($m) =>
                '[' . strtolower($m[0]) . strtoupper($m[0]) . ']', implode('|', $names));
            $properties[$key] = [
                'type' => 'array',
                'items' => ['type' => 'string', 'pattern' => '^(' . $pattern . ')$', 'examples' => $names],
            ];
        }
        foreach (new LintConfig() as $key => $default) {
            $properties[$key]['default'] = $default;
        }
        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => 'SmartyLint configuration',
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties,
        ];
    }
}
