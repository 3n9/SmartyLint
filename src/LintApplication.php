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
    public const VERSION = '1.5.0';

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    public function run(array $argv): int
    {
        try {
            return $this->execute(new CliOptions(array_slice($argv, 1)));
        } catch (\InvalidArgumentException | \UnexpectedValueException | \JsonException $error) {
            fwrite(STDERR, $error->getMessage() . PHP_EOL);
            return 2;
        }
    }

    private function execute(CliOptions $options): int
    {
        switch ($options->command) {
            case 'version':
                echo 'SmartyLint ' . self::VERSION . PHP_EOL;
                return 0;
            case 'help':
                $this->printUsage(STDOUT);
                return 0;
            case 'config-schema':
                echo json_encode(ConfigSchema::schema(), self::JSON_FLAGS) . PHP_EOL;
                return 0;
            case 'list-rules':
            case 'explain':
                $this->printRules($options);
                return 0;
        }

        $cwd = getcwd() ?: __DIR__;
        $root = $options->overrides['templateRoot'] ?? $cwd;
        $path = $options->configFile ?? (realpath($root) ?: $root) . '/.smartylintrc.json';
        $selected = $options->configFile !== null || file_exists($path) || is_link($path);
        $config = $selected ? LintConfig::fromFile($path, strict: true) : new LintConfig();
        $config = $config->withOverrides(...$options->overrides);
        if ($config->templateRoot !== null && (!is_dir($config->templateRoot) || !is_readable($config->templateRoot))) {
            throw new \InvalidArgumentException("Invalid templateRoot '{$config->templateRoot}'. Expected a readable directory.");
        }
        if (in_array('PossibleBlockTypo', $config->strictRules, true)
            && in_array('UnknownBlockOverride', $config->disabledRules, true)) {
            throw new \InvalidArgumentException('PossibleBlockTypo requires UnknownBlockOverride. Remove it from disabledRules.');
        }

        if ($options->command === 'show-config' || $options->command === 'validate-config') {
            $source = $selected ? realpath($path) : null;
            if ($options->command === 'validate-config' && $options->format === 'text') {
                echo 'Valid configuration (' . ($source ?? 'defaults') . ')' . PHP_EOL;
            } else {
                echo json_encode([
                    'valid' => true,
                    'configFile' => $source,
                    'overrides' => (object) $options->overrides,
                    'effective' => $config,
                ], self::JSON_FLAGS) . PHP_EOL;
            }
            return 0;
        }

        if ($options->paths === []) {
            $this->printUsage(STDERR);
            return 2;
        }

        $files = $this->collectFiles($options, $config);
        if ($options->isGraph()) {
            return $this->queryGraph($files, $config, $options->command, $options->argument, $options->format);
        }

        $formatter = $this->resolveFormatter($options->format);
        $cacheFile = sys_get_temp_dir() . '/smartylint-' . md5($cwd) . '.json';
        $cache = new LintCache($cacheFile, $config->fingerprint());
        $engine = new LintEngine(null, null, $cache, $config);
        $issues = $engine->lintFiles($files, $options->findUnused);
        $engine->saveCache();

        usort($issues, static fn (Issue $a, Issue $b): int => [$a->path, $a->line, $a->col] <=> [$b->path, $b->line, $b->col]);
        if ($options->errorsOnly) {
            $issues = array_values(array_filter($issues, static fn (Issue $i): bool => $i->severity === 'ERROR'));
        }

        echo $formatter->format($issues);
        foreach ($issues as $issue) {
            if ($issue->ruleId === 'lint.failure') {
                return 2;
            }
        }
        return $issues === [] ? 0 : 1;
    }

    private function printRules(CliOptions $options): void
    {
        $rows = RuleCatalog::diagnostics($options->argument);
        if ($options->format === 'json') {
            echo json_encode($rows, self::JSON_FLAGS) . PHP_EOL;
            return;
        }
        foreach ($rows as $row) {
            printf("%-28s %-24s %s\n", $row['id'], $row['name'], $row['mode']);
            if ($options->command === 'explain') {
                $hint = match ($row['mode']) {
                    'default' => "Disable with disabledRules in .smartylintrc.json.",
                    'opt-in'  => "Enable with --enable {$row['name']} or strictRules in .smartylintrc.json.",
                    'always'  => 'This check always runs.',
                    'project' => 'Run with --find-unused.',
                };
                echo "  {$row['description']} {$hint}\n";
            }
        }
    }

    /** @return list<string> */
    private function collectFiles(CliOptions $options, LintConfig $config): array
    {
        $files = [];
        foreach ($options->paths as $path) {
            if (is_file($path)) {
                $files[] = $path;
            } elseif (!is_dir($path)) {
                throw new \InvalidArgumentException("{$path}: not found");
            } elseif (!$options->recursive) {
                throw new \InvalidArgumentException("{$path}: is a directory (use --recursive to scan directories)");
            } else {
                array_push($files, ...self::findTemplateFiles($path, $config));
            }
        }

        $selected = [];
        foreach (array_unique($files) as $file) {
            foreach ($config->excludePatterns as $pattern) {
                if (fnmatch($pattern, $file) || fnmatch($pattern, basename($file))) {
                    continue 2;
                }
            }
            if (!is_readable($file)) {
                throw new \InvalidArgumentException("{$file}: not readable");
            }
            $selected[] = $file;
        }
        if ($selected === []) {
            throw new \InvalidArgumentException('No files to lint');
        }
        return $selected;
    }

    /** @param list<string> $files */
    private function queryGraph(array $files, LintConfig $config, string $mode, string $value, string $format): int
    {
        $parser = new IncludeParser(new SmartyParser(), $config->templateRoot);
        $graph = TemplateGraph::build($files, $parser, restrictToScan: true);
        if ($mode === 'graph') {
            echo $graph->toJson(self::JSON_FLAGS) . PHP_EOL;
            return 0;
        }

        $path = realpath($value);
        if ($path === false || !isset($graph->includes[$path])) {
            fwrite(STDERR, "{$value}: query target is not in the scanned templates.\n");
            return 2;
        }

        $rows = $graph->relationships($path, $mode === 'dependents');
        if ($format === 'json') {
            echo json_encode($rows, self::JSON_FLAGS) . PHP_EOL;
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

    private function resolveFormatter(string $format): OutputFormatter
    {
        return match (strtolower($format)) {
            'text'        => new TextFormatter(),
            'json'        => new JsonFormatter(),
            'sarif'       => new SarifFormatter(self::VERSION),
            'checkstyle'  => new CheckstyleFormatter(),
        };
    }

    /** @param resource $stream */
    private function printUsage($stream): void
    {
        fwrite($stream, "Usage: smarty-lint [options] <file|directory> [...]\n");
        fwrite($stream, "       smarty-lint [options] --validate-config | --show-config\n");
        fwrite($stream, "       smarty-lint --list-rules | --explain <id> | --config-schema\n");
        fwrite($stream, "\nOptions:\n");
        fwrite($stream, "  --recursive, -r         Recursively scan directories for .tpl files\n");
        fwrite($stream, "  --format <fmt>          Output format: text (default), json, sarif, checkstyle\n");
        fwrite($stream, "  --json                  Alias for --format json\n");
        fwrite($stream, "  --dependencies <file>   List templates the file includes or extends transitively\n");
        fwrite($stream, "  --dependents <file>     List templates that depend on the file transitively\n");
        fwrite($stream, "  --graph=json            Export the scanned template graph and unresolved references\n");
        fwrite($stream, "  --find-unused           Run project-wide unused-code analysis\n");
        fwrite($stream, "  --errors-only           Suppress warnings; only report errors\n");
        fwrite($stream, "  --exclude <pattern>     Exclude files or subtrees by glob (repeatable)\n");
        fwrite($stream, "  --template-root <path>  Base directory for resolving template includes\n");
        fwrite($stream, "  --max-depth <n>         Maximum recursion depth for --recursive directory scans\n");
        fwrite($stream, "  --enable <rule>         Enable an opt-in rule (repeatable), e.g. UnescapedVariable\n");
        fwrite($stream, "  --config <file>         Use a specific configuration file\n");
        fwrite($stream, "  --validate-config       Check configuration without scanning files\n");
        fwrite($stream, "  --show-config           Print the effective configuration and CLI overrides as JSON\n");
        fwrite($stream, "  --config-schema         Print the configuration JSON Schema\n");
        fwrite($stream, "  --list-rules            List rule IDs, names and activation modes\n");
        fwrite($stream, "  --explain <id>          Explain a diagnostic ID or configuration rule name\n");
        fwrite($stream, "  --help, -h              Show usage\n");
        fwrite($stream, "  --version, -V           Print version and exit\n");
    }

    /** @return list<string> */
    private static function findTemplateFiles(string $dir, LintConfig $config): array
    {
        $files = [];
        $pending = [[$dir, 0]];
        while ($pending !== []) {
            [$path, $depth] = array_pop($pending);
            // A trailing wildcard matching the directory prefix covers every descendant.
            $prefix = rtrim($path, '/') . '/';
            foreach ($config->excludePatterns as $pattern) {
                if (str_ends_with($pattern, '*') && fnmatch($pattern, $prefix)) {
                    continue 2;
                }
            }
            if (!is_readable($path) || (DIRECTORY_SEPARATOR === '/' && !is_executable($path))) {
                $glob = escapeshellarg(addcslashes($prefix, '\\*?[') . '*');
                throw new \InvalidArgumentException("{$path}: directory not readable. To skip it, try --exclude {$glob}");
            }
            try {
                $entries = new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS);
            } catch (\UnexpectedValueException $error) {
                throw new \UnexpectedValueException("{$path}: " . $error->getMessage(), previous: $error);
            }
            foreach ($entries as $entry) {
                if ($entry->isFile() && $entry->getExtension() === 'tpl') {
                    $files[] = $entry->getPathname();
                } elseif (($config->maxScanDepth === null || $depth < $config->maxScanDepth)
                    && !$entry->isLink() && $entry->isDir()) {
                    $pending[] = [$entry->getPathname(), $depth + 1];
                }
            }
        }

        sort($files);
        return $files;
    }
}
