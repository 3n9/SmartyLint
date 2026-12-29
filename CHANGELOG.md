# SmartyLint release notes

## 1.5.0 (2026-12-29)

### Upgrading from 1.4

- Update CI to distinguish findings (exit `1`) from a failed run (exit `2`). Missing or unreadable inputs now fail the run even alongside clean files. An empty scan also exits `2`.
- Recursive scans used to skip unreadable subfolders. They now report the folder on stderr and exit `2`. To omit a subtree, use a glob such as `-r templates/ --exclude 'templates/cache/*'` or add the pattern to `excludePatterns`.
- Check your configuration with `smarty-lint --validate-config` in 1.5. Malformed JSON, misspelled or unknown keys and rule names, invalid values and a missing or unreadable effective `templateRoot` now cause exit `2`. Check stderr when a configuration or input error leaves stdout empty.

### Configuration and reports

- Select a file with `--config`. A relative `templateRoot` resolves from that file's directory. A command-line `--template-root` overrides it and resolves from the working directory.
- Inspect merged settings with `--show-config`, generate an editor schema with `--config-schema` and discover checks with `--list-rules` and `--explain`.
- JSON and SARIF reports retain findings containing invalid UTF-8 by replacing malformed bytes with the Unicode replacement character.
