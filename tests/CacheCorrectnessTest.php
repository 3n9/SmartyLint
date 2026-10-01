<?php

declare(strict_types=1);

namespace SmartyLint\Tests;

use PHPUnit\Framework\TestCase;
use SmartyLint\LintApplication;
use SmartyLint\LintCache;
use SmartyLint\LintConfig;
use SmartyLint\LintEngine;

final class CacheCorrectnessTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/smartylint_cache_test_' . uniqid();
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->tmp);
    }

    private function tpl(string $name, string $source): string
    {
        $path = $this->tmp . '/' . $name . '.tpl';
        file_put_contents($path, $source);
        return $path;
    }

    public function testLibraryCacheDistinguishesAllRuleThresholds(): void
    {
        $path = $this->tpl('page', '{$x|upper|lower|escape}{if $a && $b && $c}yes{/if}');
        $cache = new LintCache($this->tmp . '/cache.json');
        $strict = new LintEngine(cache: $cache, config: new LintConfig(maxModifierChain: 2, maxConditionOperands: 2));
        $relaxed = new LintEngine(cache: $cache, config: new LintConfig(maxModifierChain: 10, maxConditionOperands: 10));
        self::assertCount(2, $strict->lintFile($path));
        self::assertSame([], $relaxed->lintFile($path));
        self::assertCount(2, $strict->lintFile($path));
    }

    public function testCliReloadsThresholdsInsteadOfReturningCachedWarnings(): void
    {
        $path = $this->tpl('page', '{$x|upper|lower|escape}');
        $cwd = getcwd();
        chdir($this->tmp);
        try {
            foreach ([2 => 1, 10 => 0] as $threshold => $expected) {
                file_put_contents('.smartylintrc.json', json_encode(['maxModifierChain' => $threshold]));
                ob_start();
                try {
                    $exit = (new LintApplication())->run(['smarty-lint', '--json', $path]);
                    $output = ob_get_contents();
                } finally {
                    ob_end_clean();
                }
                self::assertSame($expected, $exit);
                self::assertCount($expected, json_decode($output, true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            chdir($cwd);
            @unlink(sys_get_temp_dir() . '/smartylint-' . md5($this->tmp) . '.json');
        }
    }
}
