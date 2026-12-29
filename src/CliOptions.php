<?php

declare(strict_types=1);

namespace SmartyLint;

use InvalidArgumentException;

final class CliOptions
{
    private const FLAGS = [
        '--help', '-h', '--version', '-V', '--json', '--recursive', '-r',
        '--find-unused', '--errors-only', '--show-config', '--validate-config',
        '--config-schema', '--list-rules',
    ];
    private const VALUES = [
        '--format', '--enable', '--template-root', '--max-depth', '--exclude', '--config',
        '--dependencies', '--dependents', '--graph', '--explain',
    ];

    public string $format = 'text';
    public bool $recursive = false;
    public bool $findUnused = false;
    public bool $errorsOnly = false;
    public ?string $command = null;
    public ?string $argument = null;
    public ?string $configFile = null;
    /** @var list<string> */
    public array $paths = [];
    /** @var array{templateRoot?:string,maxScanDepth?:int,excludePatterns?:list<string>,strictRules?:list<string>} */
    public array $overrides = [];

    /** @param list<string> $args */
    public function __construct(array $args)
    {
        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            if ($arg === '--') {
                array_push($this->paths, ...array_slice($args, $i + 1));
                break;
            }
            if (!str_starts_with($arg, '-')) {
                $this->paths[] = $arg;
                continue;
            }

            [$flag, $value] = array_pad(explode('=', $arg, 2), 2, null);
            if (in_array($flag, self::VALUES, true)) {
                if ($value === null) {
                    $value = $args[++$i] ?? '';
                    if (str_starts_with($value, '-') && !($flag === '--max-depth' && is_numeric($value))) {
                        throw new InvalidArgumentException("Missing value for {$flag}.");
                    }
                }
                if (trim($value) === '') {
                    throw new InvalidArgumentException("Missing value for {$flag}.");
                }
            } elseif (!in_array($flag, self::FLAGS, true)) {
                throw new InvalidArgumentException("Unknown option '{$flag}'." .
                    RuleCatalog::suggest($flag, [...self::FLAGS, ...self::VALUES]));
            } elseif ($value !== null) {
                throw new InvalidArgumentException("{$flag} does not take a value.");
            }

            switch ($flag) {
                case '--help':
                case '-h':
                    $this->command = 'help';
                    return;
                case '--version':
                case '-V':
                    $this->command = 'version';
                    return;
                case '--json':
                    $this->format = 'json';
                    break;
                case '--format':
                    $this->format = strtolower($value);
                    if (!in_array($this->format, ['text', 'json', 'sarif', 'checkstyle'], true)) {
                        throw new InvalidArgumentException("Unknown format '{$value}'. Valid values: text, json, sarif, checkstyle.");
                    }
                    break;
                case '--find-unused':
                    $this->findUnused = true;
                    break;
                case '--recursive':
                case '-r':
                    $this->recursive = true;
                    break;
                case '--errors-only':
                    $this->errorsOnly = true;
                    break;
                case '--config':
                    $this->configFile = $value;
                    break;
                case '--exclude':
                    $this->overrides['excludePatterns'][] = $value;
                    break;
                case '--template-root':
                    $this->overrides['templateRoot'] = $value;
                    break;
                case '--max-depth':
                    $depth = ltrim($value, '0') ?: '0';
                    if (!ctype_digit($value) || filter_var($depth, FILTER_VALIDATE_INT) === false) {
                        throw new InvalidArgumentException('Invalid --max-depth value. Expected a non-negative integer.');
                    }
                    $this->overrides['maxScanDepth'] = (int) $depth;
                    break;
                case '--enable':
                    $this->overrides['strictRules'][] = ConfigSchema::ruleName('strictRules', $value);
                    break;
                default:
                    if ($this->command !== null) {
                        throw new InvalidArgumentException("Cannot combine --{$this->command} and {$flag}.");
                    }
                    if ($flag === '--graph' && $value !== 'json') {
                        throw new InvalidArgumentException('Expected --graph=json.');
                    }
                    $this->command = substr($flag, 2);
                    $this->argument = $value;
            }
        }

        if ($this->command !== null) {
            if ($this->findUnused || $this->errorsOnly || !in_array($this->format, ['json', 'text'], true)) {
                throw new InvalidArgumentException("--{$this->command} supports text or JSON and cannot use lint filters.");
            }
            if (!$this->isGraph() && ($this->paths !== [] || $this->recursive)) {
                throw new InvalidArgumentException("--{$this->command} does not scan files. Omit input paths and --recursive.");
            }
            if (in_array($this->command, ['list-rules', 'explain', 'config-schema'], true)
                && ($this->configFile !== null || $this->overrides !== [])) {
                throw new InvalidArgumentException("--{$this->command} does not use project configuration.");
            }
        }
    }

    public function isGraph(): bool
    {
        return in_array($this->command, ['graph', 'dependencies', 'dependents'], true);
    }
}
