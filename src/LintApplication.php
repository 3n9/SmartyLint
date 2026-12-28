<?php

declare(strict_types=1);

namespace SmartyLint;

use SmartyAst\Parser\SmartyParser;
use SmartyLint\Analysis\TemplateGraph;
use SmartyLint\Output\CheckstyleFormatter;
use SmartyLint\Output\JsonFormatter;
use SmartyLint\Output\OutputFormatter;
use SmartyLint\Output\SarifFormatter;
use SmartyLint\Output\TextFormatter;

final class LintApplication
{
    public const VERSION = '1.3.1';

    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);

        // ----------------------------------------------------------------
        // Parse CLI flags
        // ----------------------------------------------------------------
        $format = 'text';
        $recursive = false;
        $findUnused = false;
        $errorsOnly = false;
        $paths = [];
        $excludePatterns = [];
        $templateRoot = null;
        $maxScanDepth = null;
        $strictRules = [];
        $graphMode = null;
        $graphValue = null;

        for ($i = 0, $n = count($args); $i < $n; $i++) {
            $arg = $args[$i];

            if ($arg === '--version' || $arg === '-V') {
                echo 'SmartyLint ' . self::VERSION . PHP_EOL;
                return 0;
            } elseif ($arg === '--json') {
                $format = 'json';
            } elseif ($arg === '--format') {
                $format = $args[++$i] ?? 'text';
            } elseif (str_starts_with($arg, '--format=')) {
                $format = substr($arg, 9);
            } elseif (preg_match('/^--(graph|dependencies|dependents)(?:=(.*))?$/', $arg, $match)) {
                if ($graphMode !== null) {
                    fwrite(STDERR, "Choose one of --graph, --dependencies or --dependents.\n");
                    return 1;
                }
                $graphMode = $match[1];
                $graphValue = $match[2] ?? $args[++$i] ?? '';
                if ($graphValue === '' || str_starts_with($graphValue, '-') || ($graphMode === 'graph' && $graphValue !== 'json')) {
                    fwrite(STDERR, "Expected --graph=json, --dependencies <file> or --dependents <file>.\n");
                    return 1;
                }
            } elseif ($arg === '--find-unused') {
                $findUnused = true;
            } elseif ($arg === '--recursive' || $arg === '-r') {
                $recursive = true;
            } elseif ($arg === '--errors-only') {
                $errorsOnly = true;
            } elseif ($arg === '--exclude') {
                $excludePatterns[] = $args[++$i] ?? '';
            } elseif (str_starts_with($arg, '--exclude=')) {
                $excludePatterns[] = substr($arg, 10);
            } elseif ($arg === '--template-root') {
                $templateRoot = $args[++$i] ?? null;
            } elseif (str_starts_with($arg, '--template-root=')) {
                $templateRoot = substr($arg, 16);
            } elseif ($arg === '--max-depth') {
                $parsed = $this->parseMaxDepth($args[++$i] ?? null);
                if ($parsed === null) {
                    fwrite(STDERR, "Invalid --max-depth value. Expected a non-negative integer.\n");
                    return 1;
                }
                $maxScanDepth = $parsed;
            } elseif (str_starts_with($arg, '--max-depth=')) {
                $parsed = $this->parseMaxDepth(substr($arg, 12));
                if ($parsed === null) {
                    fwrite(STDERR, "Invalid --max-depth value. Expected a non-negative integer.\n");
                    return 1;
                }
                $maxScanDepth = $parsed;
            } elseif ($arg === '--enable') {
                $strictRules[] = $args[++$i] ?? '';
            } elseif (str_starts_with($arg, '--enable=')) {
                $strictRules[] = substr($arg, 9);
            } else {
                $paths[] = $arg;
            }
        }

        if ($graphMode !== null && ($findUnused || $errorsOnly || !in_array($format, ['json', 'text'], true))) {
            fwrite(STDERR, "Graph queries support text or JSON and cannot be combined with lint filters.\n");
            return 1;
        }

        if ($paths === []) {
            $this->printUsage();
            return 1;
        }

        // ----------------------------------------------------------------
        // Resolve formatter
        // ----------------------------------------------------------------
        $formatter = $this->resolveFormatter($format);
        if ($formatter === null) {
            fwrite(STDERR, "Unknown format '{$format}'. Valid values: text, json, sarif, checkstyle\n");
            return 1;
        }

        // ----------------------------------------------------------------
        // Load config file and apply CLI overrides
        // ----------------------------------------------------------------
        $cwd = getcwd();
        $cachePathBase = is_string($cwd) ? $cwd : __DIR__;
        // If --template-root is given it defines the project root, so look for
        // the config file there instead of in the working directory.
        $configBase = ($templateRoot !== null && is_dir($templateRoot))
            ? realpath($templateRoot)
            : $cachePathBase;
        $configPath = ($configBase !== false ? $configBase : $cachePathBase) . '/.smartylintrc.json';
        $config = LintConfig::fromFile($configPath)->withOverrides(
            templateRoot: $templateRoot,
            excludePatterns: $excludePatterns,
            maxScanDepth: $maxScanDepth,
            strictRules: $strictRules,
        );

        // ----------------------------------------------------------------
        // Collect files to lint
        // ----------------------------------------------------------------
        $filesToLint = [];
        foreach ($paths as $path) {
            if (is_file($path)) {
                $filesToLint[] = $path;
            } elseif (is_dir($path)) {
                if ($recursive) {
                    $filesToLint = array_merge($filesToLint, self::findTemplateFiles($path, $config->maxScanDepth));
                } else {
                    fwrite(STDERR, "{$path}: is a directory (use --recursive to scan directories)\n");
                }
            } else {
                fwrite(STDERR, "{$path}: not found\n");
            }
        }

        $filesToLint = array_values(array_unique($filesToLint));

        // Apply --exclude patterns.
        if ($config->excludePatterns !== []) {
            $filesToLint = array_values(array_filter(
                $filesToLint,
                static function (string $file) use ($config): bool {
                    foreach ($config->excludePatterns as $pattern) {
                        if (fnmatch($pattern, $file) || fnmatch($pattern, basename($file))) {
                            return false;
                        }
                    }
                    return true;
                },
            ));
        }

        if ($filesToLint === []) {
            fwrite(STDERR, "No files to lint\n");
            return 1;
        }

        // ----------------------------------------------------------------
        // Run linting
        // ----------------------------------------------------------------
        if ($graphMode !== null) {
            return $this->queryGraph($filesToLint, $config, $graphMode, $graphValue, $format);
        }

        $configFingerprint = $config->fingerprint();
        $cacheFile = sys_get_temp_dir() . '/smartylint-' . md5($cachePathBase) . '.json';
        $cache = new LintCache($cacheFile, $configFingerprint);
        $engine = new LintEngine(null, null, $cache, $config);
        $issues = $engine->lintFiles($filesToLint, $findUnused);
        $engine->saveCache();

        usort($issues, static fn (Issue $a, Issue $b): int => [$a->path, $a->line, $a->col] <=> [$b->path, $b->line, $b->col]);

        // Apply --errors-only filter.
        if ($errorsOnly) {
            $issues = array_values(array_filter($issues, static fn (Issue $i): bool => $i->severity === 'ERROR'));
        }

        echo $formatter->format($issues);

        return $issues === [] ? 0 : 1;
    }

    /** @param list<string> $files */
    private function queryGraph(array $files, LintConfig $config, string $mode, string $value, string $format): int
    {
        $parser = new IncludeParser(new SmartyParser(), $config->templateRoot);
        $graph = TemplateGraph::build($files, $parser, restrictToScan: true);
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        if ($mode === 'graph') {
            echo $graph->toJson($flags) . PHP_EOL;
            return 0;
        }

        $path = realpath($value);
        if ($path === false || !isset($graph->includes[$path])) {
            fwrite(STDERR, "{$value}: query target is not in the scanned templates.\n");
            return 1;
        }

        $rows = $graph->relationships($path, $mode === 'dependents');
        if ($format === 'json') {
            echo json_encode($rows, $flags | JSON_THROW_ON_ERROR) . PHP_EOL;
        } else {
            $prefix = getcwd() . DIRECTORY_SEPARATOR;
            $display = static fn (string $file): string => str_starts_with($file, $prefix)
                ? substr($file, strlen($prefix)) : $file;
            foreach ($rows as $row) {
                printf(
                    "[%s] %s:%d:%d %s %s\n",
                    $row['depth'] === 1 ? 'direct' : 'depth ' . $row['depth'],
                    $display($row['source']),
                    $row['line'],
                    $row['col'],
                    $row['kind'],
                    $display($row['targetPath']),
                );
            }
        }
        if ($graph->unresolved !== [] || $graph->parseProblems !== []) {
            fwrite(STDERR, "Partial graph. Use --graph=json to inspect unresolved references and parse problems.\n");
        }
        return 0;
    }

    private function resolveFormatter(string $format): ?OutputFormatter
    {
        return match (strtolower($format)) {
            'text'        => new TextFormatter(),
            'json'        => new JsonFormatter(),
            'sarif'       => new SarifFormatter(self::VERSION),
            'checkstyle'  => new CheckstyleFormatter(),
            default       => null,
        };
    }

    private function printUsage(): void
    {
        fwrite(STDERR, "Usage: smarty-lint [options] <file|directory> [...]\n");
        fwrite(STDERR, "\nOptions:\n");
        fwrite(STDERR, "  --recursive, -r         Recursively scan directories for .tpl files\n");
        fwrite(STDERR, "  --format <fmt>          Output format: text (default), json, sarif, checkstyle\n");
        fwrite(STDERR, "  --json                  Alias for --format json\n");
        fwrite(STDERR, "  --dependencies <file>   List templates the file includes or extends transitively\n");
        fwrite(STDERR, "  --dependents <file>     List templates that depend on the file transitively\n");
        fwrite(STDERR, "  --graph=json            Export the scanned template graph and unresolved references\n");
        fwrite(STDERR, "  --find-unused           Run project-wide unused-code analysis\n");
        fwrite(STDERR, "  --errors-only           Suppress warnings; only report errors\n");
        fwrite(STDERR, "  --exclude <pattern>     Exclude files matching glob pattern (repeatable)\n");
        fwrite(STDERR, "  --template-root <path>  Base directory for resolving template includes\n");
        fwrite(STDERR, "  --max-depth <n>         Maximum recursion depth for --recursive directory scans\n");
        fwrite(STDERR, "  --enable <rule>         Enable an opt-in rule (repeatable), e.g. UnescapedVariable\n");
        fwrite(STDERR, "  --version, -V           Print version and exit\n");
    }

    /** @return list<string> */
    private static function findTemplateFiles(string $dir, ?int $maxDepth = null): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        if ($maxDepth !== null) {
            $iterator->setMaxDepth($maxDepth);
        }

        foreach ($iterator as $file) {
            if ($file->isFile() && pathinfo($file->getPathname(), PATHINFO_EXTENSION) === 'tpl') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);
        return $files;
    }

    private function parseMaxDepth(mixed $value): ?int
    {
        if (!is_string($value) || $value === '' || preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

}
