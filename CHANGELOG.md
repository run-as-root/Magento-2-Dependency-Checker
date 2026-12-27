# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `bin/dependencies SHOP --upgrade TARGET` reports extension references that lose Composer dependency coverage during an upgrade. Use `--core-only` for a core checkout, `--json` for a detailed report and `--fail-on-loss` in CI.

## [1.4.1] - 2026-12-01

### Fixed
- **Package resolution** (#10): a class now resolves to the package with the most specific PSR-4 prefix, as Composer does. A package mapping a broad prefix such as `Magento\\` no longer claims every `Magento\…` class
- PSR-4 mappings into `generated/` are ignored
- A requirement is satisfied when the resolved package `replace`s or `provide`s the declared name, for example `mage-os/framework` for `magento/framework`
- Each missing package is reported once per `composer.json`

## [1.4.0] - 2026-11-30

### Added
- **Database table dependencies** (#5): the dependencies checker now reports the modules whose tables a package uses, in `composer.json` and `etc/module.xml` like class dependencies:
  - tables it extends in `etc/db_schema.xml` (a `<table>` it declares without defining the primary key)
  - tables its foreign keys point to (`referenceTable`)
  - tables named in `getTable('…')` / `getTableName('…')` calls, for example in data patches, setup scripts and resource models
  - Table owners are read from the `etc/db_schema.xml` of the installed `magento2-module` packages under `vendor/`; a table no installed module creates is ignored

### Changed
- CI tests PHP 8.2 to 8.5

## [1.3.0] - 2025-06-27

### Added
- **Modern Output Formats**: Three new command-line flags for enhanced dependency analysis
  - `--ai-prompts`: Adds AI-friendly explanations after each problem for better understanding and "one-shot" problem solving
  - `--v2`: Copy-paste ready format with full file paths and formatted code snippets (automatically enables clean output)
  - `--no-legacy`: Omits traditional output format when used with other modern flags
- **Smart Auto-Enable**: `--v2` automatically enables `--no-legacy` for intuitive clean output
- **Input Validation**: Built-in validation prevents confusing empty output scenarios
- **Comprehensive Test Suite**: 253 unit tests with 541 assertions covering all components
  - Complete coverage for Analysis, Application, Domain, and Exception layers
  - PHPUnit 12 configuration with modern PHP 8 attributes
  - GitHub Actions CI/CD workflow for automated testing
- **Enhanced Documentation**: Updated README with usage examples, output format explanations, and best practices

### Changed
- **Improved User Experience**: Modern flags provide cleaner, more useful output for CI/CD and automation
- **PHP 8 Compatibility**: Updated all test annotations to use PHP 8 attributes instead of legacy `@covers` annotations
- **Dependency Management**: Added `composer.lock` for consistent dependency versions

### Technical Details
- **New Console Methods**: Added mode detection, validation, and output formatting methods
- **Enhanced Result Interface**: Extended dependency result handling for AI-friendly output
- **Backward Compatibility**: All existing functionality preserved - classic output remains default
- **Code Quality**: Comprehensive test coverage ensures reliability and maintainability

### Usage Examples
```bash
# Modern copy-paste ready format (clean by default)
bin/dependencies /path/to/magento2 src/modules --v2

# AI-friendly explanations for instant problem solving
bin/dependencies /path/to/magento2 src/modules --ai-prompts --no-legacy

# Combined modern formats
bin/dependencies /path/to/magento2 src/modules --v2 --ai-prompts
```

This release significantly enhances the developer experience while maintaining full backward compatibility. 