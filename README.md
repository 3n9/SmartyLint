# SmartyLint

A CLI linter for [Smarty](https://www.smarty.net/) templates, powered by [SmartyAST](https://github.com/3n9/SmartyAST).

Parses each template into a typed AST and runs configurable walker-based rules. Checks include arguments and block overrides across files, traces dependencies and detects unused code.

![SmartyLint terminal output](.github/screenshots/terminal-output.png)

---

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
  - [PHAR _(recommended)_](#phar-recommended)
  - [Via Composer](#via-composer)
  - [From source](#from-source)
- [Usage](#usage)
  - [Options](#options)
  - [Exit codes](#exit-codes)
  - [Examples](#examples)
- [Dependency queries](#dependency-queries)
- [Editor Integration](#editor-integration)
  - [Neovim — nvim-lint (LazyVim)](#neovim--nvim-lint-lazyvim)
  - [Neovim — none-ls (LazyVim)](#neovim--none-ls-lazyvim)
  - [Visual Studio Code — diagnostic-languageserver](#visual-studio-code--diagnostic-languageserver)
- [Output Formats](#output-formats)
- [Configuration File](#configuration-file)
- [Rules](#rules)
  - [MissingTemplate](#missingtemplate)
  - [UnknownBlockOverride](#unknownblockoverride)
  - [PossibleBlockTypo](#possibleblocktypo)
  - [IncludeCycleDetector](#includecycledetector)
  - [DeprecatedTagWalker](#deprecatedtagwalker)
  - [RelativePathWalker](#relativepathwalker)
  - [UnusedCaptureWalker](#unusedcapturewalker)
  - [IncludeParameterWalker](#includeparameterwalker)
  - [BlockStructureWalker](#blockstructurewalker)
  - [EmptyBlockWalker](#emptyblockwalker)
  - [DeepNestingWalker](#deepnestingwalker)
  - [DuplicateBlockNameWalker](#duplicateblocknamewalker)
  - [UnusedAssignWalker](#unusedassignwalker)
  - [UnescapedVariableWalker](#unescapedvariablewalker-opt-in)
  - [SuperglobalAccessWalker](#superglobalaccesswalker-default-on)
  - [ComplexExpressionWalker](#complexexpressionwalker)
  - [ModifierTypeMismatchWalker](#modifiertypemismatchwalker)
- [`--find-unused` Analysis](#--find-unused-analysis)
  - [DeadParameterAnalyzer](#deadparameteranalyzer)
  - [UnusedBlockAnalyzer](#unusedblockanalyzer)
  - [UnusedFunctionAnalyzer](#unusedfunctionanalyzer)
- [Caching](#caching)
- [Programmatic API (`LintEngine`)](#programmatic-api-lintengine)
- [Adding Custom Walkers](#adding-custom-walkers)
- [Running Tests](#running-tests)
- [Build PHAR](#build-phar)
- [Known Parser Limitations](#known-parser-limitations)

---

## Requirements

- PHP 8.4+
- Composer _(only required for source / Composer installs)_

---

## Installation

### PHAR _(recommended)_

Download the latest pre-built binary from [GitHub Releases](https://github.com/3n9/SmartyLint/releases/latest):

```bash
curl -L https://github.com/3n9/SmartyLint/releases/latest/download/smartylint.phar \
     -o smartylint.phar
chmod +x smartylint.phar
sudo mv smartylint.phar /usr/local/bin/smartylint
```

Verify the install:

```bash
smartylint --version
```

### Via Composer

```bash
composer require 3n9/smarty-lint
vendor/bin/smarty-lint --version
```

### From source

```bash
git clone https://github.com/3n9/SmartyLint.git
cd SmartyLint
composer install
php bin/smarty-lint --version
```

---

## Usage

```
php bin/smarty-lint [options] <file|dir> [...]
```

### Options

| Flag                     | Description                                                                           |
| ------------------------ | ------------------------------------------------------------------------------------- |
| `--recursive`, `-r`      | Recursively scan a directory for `.tpl` files |
| `--format <fmt>`         | Output format: `text` (default), `json`, `sarif`, `checkstyle`                        |
| `--json`                 | Alias for `--format json`                                                             |
| `--dependencies <file>`  | List templates the file includes or extends directly or transitively |
| `--dependents <file>`    | List templates that include or extend the file directly or transitively |
| `--graph=json`           | Export the scanned graph, unresolved references and parse problems |
| `--find-unused`          | Run project-wide unused-code analysis after per-file linting                          |
| `--errors-only`          | Suppress warnings; only report `ERROR` severity issues                                |
| `--exclude <pattern>`    | Exclude files or subtrees by glob (repeatable)                                        |
| `--template-root <path>` | Base directory for resolving `{include}` / `{extends}` paths                          |
| `--max-depth <n>`        | Maximum recursion depth for `--recursive` directory scans (`0` = root directory only) |
| `--enable <rule>`        | Enable an opt-in rule (repeatable), e.g. `--enable UnescapedVariable`                 |
| `--config <file>`        | Load a specific configuration file |
| `--validate-config`      | Check configuration without scanning templates |
| `--show-config`          | Print the selected file, CLI overrides and effective settings as JSON |
| `--config-schema`        | Print the JSON Schema for `.smartylintrc.json` |
| `--list-rules`           | List diagnostic IDs, rule names and activation modes |
| `--explain <id>`         | Explain a diagnostic ID or configuration rule name |
| `--help`, `-h`           | Print usage and exit |
| `--version`, `-V`        | Print version and exit                                                                |

### Exit codes

| Code | Meaning                                                |
| ---- | ------------------------------------------------------ |
| `0`  | No issues found (or all suppressed by `--errors-only`) |
| `1`  | The scan completed with findings, including template syntax errors |
| `2`  | Invalid arguments, configuration or inputs, an empty scan, or a linter failure |

**CI change in 1.5** — Reserve `1` for completed scans with findings. Treat `2` as a failed run. Earlier versions could ignore configuration typos, missing inputs and unreadable subfolders. Unknown keys or rules, a missing `templateRoot` directory and unreadable folders in scope now fail the run. SmartyLint reports these errors on stderr and leaves stdout empty. See the [upgrade notes](CHANGELOG.md).

Use `--` before input paths that begin with a dash.

### Examples

#### Basic usage

Lint a single file:

```bash
php bin/smarty-lint templates/page.tpl
```

Lint a directory recursively:

```bash
php bin/smarty-lint --recursive templates/
```

#### Output formats

JSON output (for CI and editor integration):

```bash
php bin/smarty-lint --json --recursive templates/
```

SARIF output (for GitHub Actions and VS Code SARIF Viewer):

```bash
php bin/smarty-lint --format sarif --recursive templates/ > results.sarif
```

Checkstyle XML output (for Jenkins and PHPStorm):

```bash
php bin/smarty-lint --format checkstyle --recursive templates/
```

#### Filtering and control

Suppress warnings; report errors only:

```bash
php bin/smarty-lint --errors-only --recursive templates/
```

Exclude paths matching a glob pattern:

```bash
php bin/smarty-lint --recursive --exclude '*/vendor/*' --exclude '*/generated/*' templates/
```

Globs match the scanned path or the file name. For example, `-r templates/ --exclude 'templates/cache/*'` skips the entire cache directory before opening it. A narrower pattern such as `templates/cache/one.tpl` still requires access to the directory.

#### Project-wide analysis

Resolve `{include}` paths from a template root:

```bash
php bin/smarty-lint --template-root /var/www/app/templates --recursive templates/
```

Detect unused code across the project:

```bash
php bin/smarty-lint --find-unused --recursive templates/
```

---

## Dependency queries

To see which pages depend on a partial, scan the project and pass the partial's path to `--dependents`. Use `--dependencies` for the opposite direction. Try these commands from the repository root.

```bash
cd tests/Fixtures/project
php ../../../bin/smarty-lint -r . --template-root . --dependents partials/table.tpl
php ../../../bin/smarty-lint -r . --template-root . --dependencies pages/dashboard.tpl --json
php ../../../bin/smarty-lint -r . --template-root . --graph=json
```

The first command identifies `pages/dashboard.tpl` and the include at line 13. Query paths are relative to the working directory or absolute. The target must belong to the scanned set. The scan respects `--exclude` and `--max-depth`. Use `--template-root` separately to resolve template references.

Each query returns one row per reachable template, sorted by path. In JSON, `depth` is the shortest distance from the query target. The fields `source`, `line`, `col`, `kind` and `targetPath` identify the edge that reached the template. Cycles never return the query target itself.

Use `--graph=json` for all edges and their locations. Inspect `unresolved` for dynamic paths, unsupported resources, missing files, unconfigured roots and targets outside the scan. Check `parseProblems` for files the parser could not fully analyze. Directional queries warn on stderr when the graph is incomplete.

Graph commands run separately from linting. A successful query exits with 0 even if there are no matches or coverage is partial. Invalid queries exit with 2. Choose one graph command per invocation and omit `--find-unused` and `--errors-only`.

---

## Editor Integration

### Neovim — nvim-lint (LazyVim)

![Neovim with SmartyLint diagnostics](.github/screenshots/editor-neovim.png)

Create `lua/plugins/nvim-lint.lua` in your Neovim config:

```lua
return {
  {
    "mfussenegger/nvim-lint",
    opts = function(_, opts)
      -- Register the smartylint linter
      local lint = require("lint")
      lint.linters.smartylint = {
        name = "smartylint",
        cmd = "smartylint",
        args = { "--json" },
        stdin = false,
        append_fname = true,
        stream = "stdout",
        ignore_exitcode = true,
        parser = function(output)
          if not output or output:match("^%s*$") then
            return {}
          end
          local issues = vim.json.decode(output) or {}
          local diagnostics = {}
          for _, issue in ipairs(issues) do
            table.insert(diagnostics, {
              lnum     = issue.line - 1,
              col      = issue.col - 1,
              message  = issue.message,
              severity = issue.severity == "ERROR"
                and vim.diagnostic.severity.ERROR
                or  vim.diagnostic.severity.WARN,
              source   = "smartylint",
            })
          end
          return diagnostics
        end,
      }

      -- Attach to Smarty files
      opts.linters_by_ft = opts.linters_by_ft or {}
      opts.linters_by_ft.smarty = { "smartylint" }
    end,
  },
}
```

Neovim doesn't have a built-in `smarty` filetype. Add this to detect `.tpl` files:

```lua
vim.filetype.add({ extension = { tpl = "smarty" } })
```

### Neovim — none-ls (LazyVim)

Create `lua/plugins/none-ls.lua` in your Neovim config:

```lua
return {
    "nvimtools/none-ls.nvim",
    optional = true,
    opts = function(_, opts)
      local null_ls = require("null-ls")
      local helpers = require("null-ls.helpers")
      local methods = require("null-ls.methods")
      local smarty_lint_bin = vim.env.SMARTY_LINT_BIN

      if not smarty_lint_bin or smarty_lint_bin == "" then
        smarty_lint_bin = vim.fn.exepath("smarty-lint")
      end

      if smarty_lint_bin ~= "" then
        local smarty_lint = helpers.make_builtin({
          name = "smarty-lint",
          meta = {
            url = "https://github.com/3n9/SmartyLint",
            description = "Lint Smarty templates and report diagnostics",
          },
          method = {
            methods.internal.DIAGNOSTICS_ON_OPEN,
            methods.internal.DIAGNOSTICS_ON_SAVE,
          },
          filetypes = { "smarty" },
          generator_opts = {
            command = smarty_lint_bin,
            args = { "--json", "$FILENAME" },
            to_stdin = false,
            format = "json",
            check_exit_code = function()
              return true
            end,
            on_output = function(params)
              if type(params.output) ~= "table" then
                return {}
              end

              local diagnostics = {}
              for _, item in ipairs(params.output) do
                diagnostics[#diagnostics + 1] = {
                  row = item.line or 1,
                  col = item.col or 1,
                  message = item.message or "",
                  source = "smarty-lint",
                  severity = item.severity == "ERROR" and vim.diagnostic.severity.ERROR or vim.diagnostic.severity.WARN,
                }
              end

              return diagnostics
            end,
          },
          factory = helpers.generator_factory,
        })

        table.insert(opts.sources, smarty_lint)
      end

      return opts
    end,
}
```

Neovim doesn't have a built-in `smarty` filetype. Add this to detect `.tpl` files:

```lua
vim.filetype.add({ extension = { tpl = "smarty" } })
```

---

### Visual Studio Code — diagnostic-languageserver

Install the [diagnostic-languageserver](https://marketplace.visualstudio.com/items?itemName=lgbtm.diagnostic-language-server) extension, then add this to your workspace or user `settings.json`:

```json
{
  "diagnostic-languageserver.linters": {
    "smartylint": {
      "command": "smartylint",
      "args": ["--json", "%filepath"],
      "sourceName": "SmartyLint",
      "parseJson": {
        "errorsRoot": "",
        "line": "line",
        "column": "col",
        "message": "${message}",
        "security": "severity"
      },
      "securities": {
        "ERROR": "error",
        "WARNING": "warning"
      }
    }
  },
  "diagnostic-languageserver.filetypes": {
    "smarty": "smartylint"
  }
}
```

VS Code doesn't recognise `.tpl` as Smarty by default. Install the [Smarty Template Support](https://marketplace.visualstudio.com/items?itemName=aswinkumar863.smarty-template-support) extension, or add a manual association:

```json
{
  "files.associations": {
    "*.tpl": "smarty"
  }
}
```

---

## Output Formats

**Text (default):**

```
templates/page.tpl:12:5: [ERROR] {php} tag is deprecated
templates/partials/item.tpl:3:1: [WARNING] Missing required parameter 'title' when including 'partials/card.tpl'
```

**JSON (`--json` or `--format json`):**

```json
[
  {
    "path": "templates/page.tpl",
    "line": 12,
    "col": 5,
    "severity": "ERROR",
    "message": "{php} tag is deprecated",
    "ruleId": "tag.deprecated",
    "relatedLocations": []
  }
]
```

Use `ruleId` for automation. Parser diagnostics retain their original codes. JSON and SARIF include related declaration locations when available. Text output shows these below the primary finding. Checkstyle uses the ID as the `source` attribute. Configuration continues to use the rule names below.

**SARIF 2.1.0 (`--format sarif`)** — for GitHub Actions, VS Code SARIF Viewer:

```json
{
    "$schema": "https://raw.githubusercontent.com/.../sarif-schema-2.1.0.json",
    "version": "2.1.0",
    "runs": [{ "tool": { "driver": { "name": "SmartyLint", ... } }, "results": [...] }]
}
```

**Checkstyle XML (`--format checkstyle`)** — for Jenkins, PHPStorm:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<checkstyle version="8.0">
  <file name="templates/page.tpl">
    <error line="12" column="5" severity="error" message="{php} tag is deprecated" source="tag.deprecated"/>
  </file>
</checkstyle>
```

---

## Configuration File

The CLI looks for `.smartylintrc.json` in the working directory. With `--template-root`, it looks only in that directory. An explicit `--config <file>` takes precedence over both locations.

A relative `templateRoot` in the configuration file resolves from the directory containing that file. For example, with `--config proj/.smartylintrc.json`, the setting `"templateRoot": "templates"` selects `proj/templates`. Command-line paths, including `--template-root`, resolve from the working directory.

If automatic discovery finds no file, SmartyLint uses defaults. A file named with `--config` must exist. Every scan checks the selected file for malformed JSON, unknown settings or rules, invalid types and out-of-range thresholds. The effective template root must be a readable directory.

### Check settings before scanning

```sh
php bin/smarty-lint --validate-config
php bin/smarty-lint --config .smartylintrc.json --validate-config
php bin/smarty-lint --show-config --max-depth=0 --enable MissingTemplate
php bin/smarty-lint --config-schema > smartylint.schema.json
```

`--show-config` and `--validate-config --json` print `configFile` (the absolute path or `null` for defaults), `overrides` (settings supplied on the command line), `effective` (merged settings) and `valid`. Omit template paths for these commands. To use the generated schema in an editor, add `"$schema": "./smartylint.schema.json"` to the configuration object. The CLI ignores this editor hint.

### Example configuration

```json
{
  "templateRoot": "templates",
  "maxNestingDepth": 4,
  "maxScanDepth": 3,
  "maxModifierChain": 3,
  "maxConditionOperands": 3,
  "disabledRules": ["DeprecatedTag"],
  "excludePatterns": ["*/vendor/*", "*/generated/*"]
}
```

| Key               | Type     | Description                                                                                                                                                                                           |
| ----------------- | -------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `templateRoot`    | string   | Base directory for resolving `{include}` / `{extends}` paths                                                                                                                                          |
| `maxNestingDepth` | int      | Maximum block nesting depth before `DeepNestingWalker` warns (default `5`)                                                                                                                            |
| `maxScanDepth`    | int      | Maximum depth for recursive directory scans (`0` = root directory only, omitted = unlimited)                                                                                                          |
| `maxModifierChain` | int     | Maximum modifier chain length before `ComplexExpressionWalker` warns (default `3`; positive integer) |
| `maxConditionOperands` | int | Maximum number of logical operands before `ComplexExpressionWalker` warns (default `3`; positive integer) |
| `disabledRules`   | string[] | Default-on walker names to disable (case-insensitive): `DeprecatedTag`, `RelativePath`, `BlockStructure`, `IncludeParameter`, `UnusedCapture`, `EmptyBlock`, `DeepNesting`, `DuplicateBlockName`, `UnusedAssign`, `SuperglobalAccess`, `ComplexExpression`, `ModifierTypeMismatch`, `UnknownBlockOverride` |
| `strictRules`     | string[] | Opt-in rules to enable (off by default): `UnescapedVariable`, `MissingTemplate`, `PossibleBlockTypo`                                                                                                                                          |
| `excludePatterns` | string[] | Globs for files or subtrees                                                                                                                                                                           |

CLI values for `--template-root` and `--max-depth` override the corresponding config settings. Repeatable `--exclude` and `--enable` values are added to `excludePatterns` and `strictRules`, respectively.

---

## Rules

Run `php bin/smarty-lint --list-rules` to see SmartyLint checks. Use `--explain include.typeMismatch` for a single diagnostic or `--explain IncludeParameter` for all diagnostics controlled by that rule. Both commands accept `--json` and work even if the project's configuration is broken. SmartyAST supplies parser codes separately.

Use the rule name in configuration. Rules marked `default` can go in `disabledRules`. Rules marked `opt-in` can go in `strictRules` or be enabled with `--enable`. Project rules run with `--find-unused`. The include cycle check always runs.

| Rule                         | Key (for config)       | On by default | Reads dependencies | Description                                                       |
| ---------------------------- | ---------------------- | :-----------: | :---------------------: | ----------------------------------------------------------------- |
| `MissingTemplate` | `missingtemplate` | ⚙️ opt-in | ✅ | Unresolved literal include and parent paths |
| `UnknownBlockOverride` | `unknownblockoverride` | ✅ | ✅ | Overrides without a reachable matching block |
| `PossibleBlockTypo` | `possibleblocktypo` | ⚙️ opt-in | ✅ | Likely spelling mistakes when block coverage is incomplete |
| `IncludeCycleDetector`       | _(always on)_          |   ✅ always   |       ✅       | Circular `{include}` / `{extends}` dependency chains              |
| `BlockStructureWalker`       | `blockstructure`       |      ✅       |            —            | Structural errors in `{if}/{else}/{elseif}` blocks                |
| `DeprecatedTagWalker`        | `deprecatedtag`        |      ✅       |            —            | Use of deprecated tags (`{php}`, `{insert}`)                      |
| `RelativePathWalker`         | `relativepath`         |      ✅       |            —            | Relative paths in `{include}` / `{extends}`                       |
| `IncludeParameterWalker`     | `includeparameter`     |      ✅       |       ✅       | Missing or mistyped `@param` arguments in `{include}`     |
| `UnusedCaptureWalker`        | `unusedcapture`        |      ✅       |            —            | `{capture}` blocks whose variable is never read                   |
| `EmptyBlockWalker`           | `emptyblock`           |      ✅       |            —            | `{if}`, `{foreach}` etc. blocks with only whitespace content      |
| `DeepNestingWalker`          | `deepnesting`          |      ✅       |            —            | Block nesting exceeding `maxNestingDepth` (default 5)             |
| `DuplicateBlockNameWalker`   | `duplicateblockname`   |      ✅       |            —            | `{block}` names declared more than once in the same file          |
| `UnusedAssignWalker`         | `unusedassign`         |      ✅       |            —            | `{assign}` variables never read in the same template              |
| `SuperglobalAccessWalker`    | `superglobalaccess`    |      ✅       |            —            | Direct access to `$smarty.get.*`, `$smarty.post.*`, etc.          |
| `ComplexExpressionWalker`    | `complexexpression`    |      ✅       |            —            | Modifier chains or boolean conditions exceeding configured limits |
| `ModifierTypeMismatchWalker` | `modifiertypemismatch` |      ✅       |            —            | Modifier used on an expression of an incompatible inferred type   |
| `UnescapedVariableWalker`    | `unescapedvariable`    |   ⚙️ opt-in   |            —            | Variables printed without an HTML-escaping modifier               |

Default-on walkers can be disabled via `disabledRules` in `.smartylintrc.json` or `LintConfig`; `IncludeCycleDetector` is always active. Opt-in rules must be explicitly enabled via `--enable <key>` or `strictRules` in the config file. Rules marked **Reads dependencies** resolve files from disk: absolute paths are used directly; other paths are tried under the template root, if configured, then relative to the calling template's directory. A template root is optional. Dynamic paths are skipped. Enable `MissingTemplate` to report unresolved literal file paths.

---

### MissingTemplate

Enable with `--enable MissingTemplate` or `"strictRules": ["MissingTemplate"]`. For each unresolved literal `{include}` or `{extends}`, `template.missing` lists the paths tried in order. With no root configured, the warning explains that relative paths were checked only beside the caller.

Plain filesystem paths and `file:` references are supported. Dynamic paths and custom resources such as `db:card` appear in the graph coverage report without triggering this warning.

### UnknownBlockOverride

If a child overrides `contnet` while the layout declares `content`, `block.unknownOverride` warns at the child and links to the likely declaration. Tied suggestions are omitted. Only top-level overrides are checked because nested blocks can introduce new names.

SmartyLint follows the bodies that can render for each page. For example, suppose `base.tpl` contains the following block.

```smarty
{block name="body"}{include file="sidebar.tpl"}{/block}
```

If a child replaces `body`, the default include disappears. A `sidebar` block declared only in that partial can no longer be overridden by the child. An include inside a misspelled override cannot supply its own missing target.

Using `append`, `prepend` or `{$smarty.block.parent}` can keep the default body active. If an intermediate layout uses `append` or `prepend`, Smarty still renders the base body when a page replaces the intermediate body. An explicit `{$smarty.block.parent}` call inside the replaced body disappears with it.

The `hide` flag suppresses a block only when it has no child override. Once a page overrides that block, an intermediate layout can still use `append`, `prepend` or `{$smarty.block.child}` to wrap the page's content.

Plain includes share the active layout. When an active parent includes a template with its own `{extends}` chain, the included layout has a separate set of blocks. A wrapper with no blocks can instead delegate to the first included layout. If the wrapper chooses between layouts with `{if}`, SmartyLint checks each branch separately, even when both layouts extend the same root.

SmartyLint checks both paths of a conditional override. If a child or intermediate layout includes an override inside `{if}`, the default body can still render when the condition is false. This also applies when the include goes through a wrapper.

Nested choices can multiply the number of possible layouts. SmartyLint checks up to 1,024 distinct combinations of registered templates per page. If more are possible, it treats coverage as incomplete and skips definitive override and unused-block warnings for the affected layout. Ordinary includes within a rendered body share the same limit without consuming additional combinations.

Unresolved references inside discarded bodies do not suppress this check. When a reachable template is dynamic, missing or malformed, SmartyLint avoids a definitive warning. Disable block override analysis with `"disabledRules": ["UnknownBlockOverride"]`.

### PossibleBlockTypo

Enable `--enable PossibleBlockTypo` to receive a `block.possibleTypo` warning when incomplete coverage prevents a definitive answer but a single known declaration is a close spelling match. For example, if the layout declares `content` and includes `$themeHeader`, the child override `contnet` gets a suggestion. An unrelated name stays silent. This option requires `UnknownBlockOverride` to be enabled.

### IncludeCycleDetector

Reports circular dependencies between templates via `{include}` or `{extends}` tags. Both direct self-inclusion and indirect cycles across any number of templates are detected.

```smarty
{* ERROR: Include cycle detected: a.tpl -> b.tpl -> a.tpl *}
{include file="b.tpl"}
```

```smarty
{* ERROR: Include cycle detected: a.tpl -> b.tpl -> a.tpl *}
{extends file="b.tpl"}
```

This check is always active and cannot be disabled via `disabledRules`.

---

### DeprecatedTagWalker

Reports use of deprecated Smarty tags.

| Tag        | Message                      |
| ---------- | ---------------------------- |
| `{php}`    | `{php} tag is deprecated`    |
| `{insert}` | `{insert} tag is deprecated` |

---

### RelativePathWalker

Reports paths containing `./` or `../` in `{include}`, `{extends}`, and `{config_load}` tags. These paths are fragile because they depend on the calling template's location.

```smarty
{* ERROR *}
{include file="../partials/item.tpl"}

{* OK *}
{include file="partials/item.tpl"}
```

---

### UnusedCaptureWalker

Reports `{capture}` blocks whose assigned variable is never read.

```smarty
{capture assign="sidebar"}
    ...content...
{/capture}

{* WARNING: The variable 'sidebar' from capture 'assign' is never used. *}
```

Supports both `assign=` and `name=` attribute forms. Detects usage of `$sidebar` and `$smarty.capture.sidebar`.

---

### IncludeParameterWalker

Reports missing required arguments (`include.missingParameter`) and incompatible types (`include.typeMismatch`). The caller and the included template share the same `@param` syntax.

**Declaring required parameters in a template:**

```smarty
{* @param string $title  Card title (required)
   @param string $body   Card body text (required) *}
<div class="card">
    <h2>{$title}</h2>
    <p>{$body}</p>
</div>
```

**Calling with a missing parameter:**

```smarty
{* WARNING: Missing required parameter 'body' *}
{include file="partials/card.tpl" title="Hello"}
```

**Notes:**

- Use one multiline comment or consecutive comments at the top of the template. Whitespace is allowed between comments. The first tag or non-whitespace content ends the declarations.
- Literal values and variables are checked against `string`, `int`, `float`, `bool` and `array` at the include site. An `int` is accepted where `float` is declared. Unknown types do not cause mismatch warnings.
- Smarty control attributes such as `assign` and `cache_id` are excluded. Both checks can be disabled with `"disabledRules": ["IncludeParameter"]`.
- Parameters with defaults or optional ones should not use `@param` (or be excluded from the comment).

---

### BlockStructureWalker

Reports structural issues in `{if}/{else}/{elseif}` blocks.

| Issue                                                     | Severity |
| --------------------------------------------------------- | -------- |
| `{else}` or `{/if}` misaligned with opening `{if}`        | WARNING  |
| `{elseif}` or `{else}` after a previous `{else}`          | ERROR    |
| `{else}` tag used with a condition (should be `{elseif}`) | ERROR    |
| Multiple `{else}` blocks in the same `{if}`               | ERROR    |

---

### EmptyBlockWalker

Warns when `{if}`, `{foreach}`, `{for}`, `{while}`, or `{section}` blocks contain nothing but whitespace — almost always a bug.

```smarty
{* WARNING: Empty if block has no content. *}
{if $submitted}{/if}
```

Blocks with `{else}` or `{elseif}` branches are not reported, even if the main body is empty.

---

### DeepNestingWalker

Warns when block tags are nested deeper than `maxNestingDepth` (default `5`, configurable via `.smartylintrc.json` or `LintConfig`).

```smarty
{* WARNING: Block if nesting depth 6 exceeds maximum of 5. *}
{if $a}{if $b}{if $c}{if $d}{if $e}{if $f}...{/if}{/if}{/if}{/if}{/if}{/if}
```

Only the outermost violating block is reported (inner blocks are implied).

---

### DuplicateBlockNameWalker

Warns when `{block name="..."}` is declared more than once in the same template file. Duplicate block names cause Smarty to silently use the first definition and ignore all subsequent ones.

```smarty
{block name="header"}<h1>Title</h1>{/block}
{block name="content"}<p>Main</p>{/block}
{* WARNING: Duplicate block name 'header': already defined in this template. *}
{block name="header"}<h2>Oops</h2>{/block}
```

---

### UnusedAssignWalker

Warns when `{assign var="x"}` (or the shorthand `{assign $x = ...}`) sets a variable that is never referenced anywhere in the same template — either as a print expression or as a tag argument.

```smarty
{assign var="title" value="Hello"}
{assign var="unused" value="world"}  {* WARNING: $unused is assigned but never used *}
<h1>{$title}</h1>
```

Covers both the named (`var=`) and shorthand forms, as well as `{append}`.

---

### UnescapedVariableWalker _(opt-in)_

Warns when a variable is printed without an HTML-escaping modifier. Because Smarty does not auto-escape output, `{$var}` renders the raw value and is a potential XSS vector.

**Enable via CLI:**

```bash
php bin/smarty-lint --enable UnescapedVariable --recursive templates/
```

**Enable via config file:**

```json
{
  "strictRules": ["UnescapedVariable"]
}
```

```smarty
{* WARNING: printed without escaping modifier *}
{$name}
{$title|upper}

{* OK *}
{$name|escape}
{$name|escape:'html'}
{$name|escape:'htmlall'}
```

The recognised escape modifier is `escape` (all `escape:*` type variants are covered).

---

### SuperglobalAccessWalker _(default on)_

Warns when a template reads HTTP input or server environment data directly via `$smarty.get.*`, `$smarty.post.*`, `$smarty.request.*`, `$smarty.cookies.*`, `$smarty.server.*`, `$smarty.env.*`, or `$smarty.session.*`.

Templates should receive pre-processed, validated data from the controller. Direct superglobal access makes templates hard to test and bypasses input validation, which can introduce XSS or injection vulnerabilities.

**Disable via config file** (if your codebase intentionally uses superglobals in templates):

```json
{
  "disabledRules": ["SuperglobalAccess"]
}
```

```smarty
{* WARNING: direct superglobal access *}
{$smarty.get.q}
{$smarty.post.name}
{if $smarty.session.user}...{/if}
{include file="partial.tpl" title=$smarty.request.title}

{* OK — variable assigned by controller *}
{$search_query}
{$current_user}
```

The rule fires on any use of the value — print, condition, tag argument — not only unescaped output.

---

### ComplexExpressionWalker

Warns when a modifier chain exceeds `maxModifierChain` or a boolean expression exceeds `maxConditionOperands`. Both settings default to `3` and can be set in `.smartylintrc.json` or `LintConfig`.

```smarty
{* WARNING: Modifier chain length 4 exceeds maximum of 3 *}
{$title|strip|lower|truncate:40|escape}

{* WARNING: Condition has 4 operands, exceeding maximum of 3 *}
{if $a && $b && $c && $d}Visible{/if}
```

Checks print expressions and tag arguments, plus `{elseif}` conditions. Logical operands are counted across `&&` and `||`; a comparison or arithmetic expression counts as one operand. Disable with `"disabledRules": ["ComplexExpression"]`.

---

### ModifierTypeMismatchWalker

Warns when a modifier receives an incompatible inferred input type. Types are inferred within each template from annotations, assignments, and captures, using the types available at each expression. Uncertain types do not produce mismatch warnings.

```smarty
{assign var="items" value=[1, 2, 3]}
{* WARNING: Modifier |upper expects string but input is inferred as array. *}
{$items|upper}

{* OK: implode produces a string for upper *}
{$items|implode:", "|upper}
```

| Expected input | Modifiers |
| -------------- | --------- |
| `string` | `truncate`, `upper`, `lower`, `nl2br`, `strip`, `strip_tags`, `wordwrap`, `escape`, `count_words` |
| `string` or `int` timestamp | `date_format` |
| `array` | `count`, `implode`, `join` |

Modifier output types are propagated along the chain: `count` and `count_words` return `int`; the other listed modifiers return `string`. Unknown custom modifiers reset the inferred type to `unknown`. Only the first mismatch in a chain is reported. Disable with `"disabledRules": ["ModifierTypeMismatch"]`.

---

## `--find-unused` Analysis

Enables project-wide analysis for dead code. Best used with `--recursive` to give the analyzer full project context.

Three sub-analyzers run after per-file linting:

### DeadParameterAnalyzer

Warns when a named argument passed to `{include}` is never referenced in the included template.

Variable usage follows nested includes and template inheritance. Explicit include
arguments shadow inherited values; built-in attributes such as `assign` and
`cache_id` are not treated as template parameters. Unresolved or unscanned
dependencies suppress uncertain dead-parameter warnings.

```smarty
{* WARNING: Dead parameter 'color' passed to 'partials/item.tpl' is never referenced *}
{include file="partials/item.tpl" name=$product.name color="red"}
```

### UnusedBlockAnalyzer

Reports `block.neverOverridden` for block declarations with no matching override in the scanned project. This uses the same per-page block resolution as `UnknownBlockOverride`. Overrides in grandchildren and reachable included partials count. A match in one partial leaves unrelated declarations of the same name unchanged.

Scan all relevant templates for reliable results. If SmartyLint cannot resolve the `{extends}` chain or a child's top-level includes, it skips unused-block warnings for the affected layout and dependencies. A dynamic include inside a rendered block leaves these warnings enabled because it cannot register overrides for the active layout. An unoverridden block can still render default content.

```smarty
{* layouts/base.tpl *}
{block name="sidebar"}{/block}   {* WARNING if no child overrides "sidebar" *}

{* pages/home.tpl *}
{extends file="layouts/base.tpl"}
{block name="content"}...{/block}
```

### UnusedFunctionAnalyzer

Warns when a `{function}` definition is never called anywhere in the scanned files.

```smarty
{* partials/helpers.tpl *}
{function name="render_badge"}...{/function}   {* WARNING if never called *}
```

Shorthand invocations (`{render_badge label="x"}`) are detected in addition to explicit `{call name="render_badge"}`.

---

## Caching

SmartyLint caches diagnostics in `sys_get_temp_dir()` (e.g. `/tmp/smartylint-<hash>.json`), keyed by the directory where `smartylint` is run. Cached results are invalidated automatically when:

- A template or dependency changes, including a previously missing include being created
- Include resolution changes, such as a symlink target or a higher-priority template-root candidate
- Any configuration setting changes, including modifier-chain and condition-complexity thresholds
- The SmartyLint or SmartyAST implementation, or PHP version, changes

Reused library engines also refresh their in-memory parsed templates after edits.
The cache distinguishes configurations even when several engines share one cache.

No cache files are written into your project directory, so no `.gitignore` entry is needed.

---

## Programmatic API (`LintEngine`)

Use `LintEngine` directly to integrate SmartyLint into editors, LSP servers, or CI scripts without parsing CLI arguments:

```php
use SmartyLint\LintEngine;
use SmartyLint\LintConfig;
use SmartyLint\LintCache;

$config = new LintConfig(
    templateRoot: '/var/www/app/templates',
    disabledRules: ['DeprecatedTag'],
    excludePatterns: ['*/generated/*'],
    maxNestingDepth: 4,
    maxScanDepth: 3,
);

$cache = new LintCache('/tmp/smartylint.cache');
$engine = new LintEngine(cache: $cache, config: $config);

// Lint a single file
$issues = $engine->lintFile('/var/www/app/templates/page.tpl');

// Recursively collect templates for project-wide analysis.
$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(
        $config->templateRoot,
        FilesystemIterator::SKIP_DOTS,
    ),
);
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'tpl') {
        $files[] = $file->getPathname();
    }
}
$issues = $engine->lintFiles($files, findUnused: true);

$engine->saveCache();

foreach ($issues as $issue) {
    printf("[%s] %s:%d:%d %s\n",
        $issue->severity, $issue->path, $issue->line, $issue->col, $issue->message);
}
```

`lintFiles()` processes the paths supplied by the caller. Directory scanning, `maxScanDepth`, and `excludePatterns` filtering are handled by the CLI; library callers must implement their own collection and filtering as needed.

`LintConfig` can also be loaded from a JSON file:

```php
$config = LintConfig::fromFile('/project/.smartylintrc.json');
```

Existing library calls retain their permissive defaults. Use `LintConfig::fromFile($path, strict: true)` to require a readable file, validate its JSON settings and resolve a relative `templateRoot` from the configuration directory. Invalid input throws `InvalidArgumentException`. The CLI also checks the effective template directory and rule dependencies after merging overrides.

Use `inferTypes()` to inspect the variable types known at the end of a template:

```php
$types = $engine->inferTypes('/var/www/app/templates/page.tpl');
// For {assign var="title" value="Hello"}: ['title' => 'string']
```

Keys are variable names without `$`. Type values are `string`, `int`, `float`, `bool`, `array`, or `unknown`. Conflicting or uncertain control-flow outcomes can yield `unknown`; inference is limited to the supplied template.

---

## Adding Custom Walkers

Implement the `NodeWalker` interface to add your own rules. The walker's `onNode()` is called for every node in the AST in depth-first order.

```php
use SmartyAst\Ast\Node;
use SmartyAst\Ast\TagLike;
use SmartyLint\IssueCollector;
use SmartyLint\Walker\NodeWalker;

final class NoHardcodedUrlWalker implements NodeWalker
{
    public function onNode(Node $node, string $path, IssueCollector $issues): void
    {
        if (!($node instanceof TagLike)) {
            return;
        }
        foreach ($node->resolveTag()->arguments as $arg) {
            $val = $arg->value instanceof \SmartyAst\Ast\LiteralExpressionNode
                ? $arg->value->value : null;
            if (is_string($val) && str_starts_with($val, 'http://')) {
                $issues->add($path, $node->resolveTag()->span->start->line,
                    $node->resolveTag()->span->start->column,
                    'WARNING', "Hard-coded HTTP URL: {$val}", 'url.hardcodedHttp');
            }
        }
    }
}
```

The current `Linter` is final and has no public API for injecting walkers. To integrate this rule into SmartyLint itself, add it to the built-in walker registry in `src/Linter.php`. For a separate integration, parse with SmartyAST and traverse the AST yourself:

```php
$result = (new \SmartyAst\Parser\SmartyParser())->parseFile('/project/templates/page.tpl');
$issues = new IssueCollector();
$walker = new NoHardcodedUrlWalker();
$visit = function (Node $node) use (&$visit, $walker, $issues): void {
    $walker->onNode($node, '/project/templates/page.tpl', $issues);
    foreach ($node->children() as $child) {
        $visit($child);
    }
};
$visit($result->ast);
$customIssues = $issues->all();
```

This traversal collects only custom-rule issues; parser diagnostics are available separately in `$result->diagnostics`. For walkers that need to react after all children are visited (e.g., depth tracking), implement `ExitAwareNodeWalker`, which adds an `onExit()` callback. SmartyLint's traversal invokes it automatically; a separate traversal must invoke it after visiting the children.

---

## Running Tests

```bash
composer test
```

List the tests in your checkout with the following command.

```bash
vendor/bin/phpunit --list-tests
```

### Optional Smarty rendering tests

The block resolution tests run without Smarty. Set `SMARTYLINT_SMARTY_AUTOLOAD` to a trusted Composer autoloader with Smarty 5 installed to also verify the rendered output of the fixed test templates. The following commands create an isolated installation.

```bash
runtime="$(mktemp -d)"
composer --working-dir="$runtime" require 'smarty/smarty:^5' --no-interaction
SMARTYLINT_SMARTY_AUTOLOAD="$runtime/vendor/autoload.php" vendor/bin/phpunit tests/BlockResolutionTest.php
```

The CLI never executes application templates. Smarty is only loaded by the optional rendering tests.

## Build PHAR

Build a standalone executable PHAR:

```bash
composer build-phar
```

Run it directly:

```bash
php dist/smartylint.phar --version
php dist/smartylint.phar --recursive templates/
```

Use `--help` for usage on stdout. Running without arguments prints usage to stderr and exits with code `2`.

---

## Known Parser Limitations

Numeric segments in property paths, such as `{$sections.0.title}`, are not supported by the underlying SmartyAST parser and produce parse errors. Use bracket indexing instead: `{$sections[0].title}`.

`$smarty.get.*` and `$smarty.session.*` parse successfully. Their default warnings come from `SuperglobalAccessWalker`, not from a parser limitation.
