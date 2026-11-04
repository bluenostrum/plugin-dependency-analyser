# AGENTS.md

This file provides guidance to AI coding agents when working with code in this repository.

## Overview

This is the shared dependency analysis package (`bluenostrum/plugin-dependency-analyser`): a Composer plugin whose `composer deps` command runs composer-dependency-analyser with `composer-dependency-analyser.php`, the configuration every bluenostrum repository shares, and `Bluenostrum\DependencyAnalyser\Preset`, which it returns. Its one runtime bluenostrum dependency is `bluenostrum/plugin-composer`, the reading of a project every tool plugin shares (`Project`, `Problems`, `InvalidSettings`, `SharedExclusions`), which `Preset` runs on inside the analyser process. `README.md` documents the consumer side.

## Commands

Every tool runs as a Composer command a sibling bluenostrum plugin provides, each owning its whole command line (no path or option narrows a run): `phpstan`, `psalm`, `phpunit`, `phpcs` (`--fix` runs phpcbf), `rector` (`--fix` rewrites), `fix` (rector then phpcs, both fixing), `lint`, `coverage`, `infection` (whole tree, CI, 100% MSI; `--diff` the files changed against `origin/main`). Also `composer audit`, `composer validate --strict`, `composer normalize --dry-run`. Composer never loads a root package as a plugin, so `deps` here is this repository's own script, running the analyser on the root `composer-dependency-analyser.php` the package ships. A scoped run by hand goes to the tool itself on the configuration the commands write under `var/`: `vendor/bin/phpstan analyse -c var/phpstan.neon src`, `vendor/bin/psalm -c var/psalm.xml src`, `vendor/bin/phpunit -c var/phpunit.xml --filter Settings`, `vendor/bin/phpcbf --standard=var/phpcs.xml.dist src`.

The tools read this repository's additions from `extra.bluenostrum` in `composer.json`, each entry scoped to paths with a reason; the files `composer phpcs` and `composer phpstan` write from them go under `var/` on every run, so the root holds no tool file. The pipelines and the git hooks come from `bluenostrum/plugin-captainhook`; `extra.bluenostrum.captainhook.verify` adds `composer deps`, the own script, to `verify`.

| Command | Runs | Use |
|---|---|---|
| `composer install` | The dependencies, then the git hooks | Fresh checkout or worktree, before any pipeline |
| `composer verify` | `doctor`, then every tool in parallel; prints only failed logs and a summary line (`VERIFY_VERBOSE=1` for all) | An answer without a stamp |
| `composer pre-commit` | `verify`, skipped when the tree is unchanged since its last pass | Once before committing; the commit hook trusts its stamp |
| `composer pre-push` | `verify`, same stamp rule under its own stamp | Push hook |
| `composer ci` | Every tool serially, then full Infection | CI, on PHP 8.5 (`.github/workflows/test.yml`) |

### Validation Loop

Iterate with scoped runs of the tools, then run `composer pre-commit` once. Every step passes with zero errors.

## Architecture

- `src/Composer/` — The Composer plugin (`Plugin`, `extra.class` in `composer.json`; the package's type is `composer-plugin`), its `Commands` capability and `DepsCommand`: `composer deps`, the analyser on `composer-dependency-analyser.php` with `XDEBUG_MODE=off`, failing with the fix when the analyser executable is missing from Composer's bin directory; no argument or option a project could weaken the run with. `extra.bluenostrum.plugin` in `composer.json` declares the command and the settings key to `bluenostrum/plugin-captainhook`, whose `verify` runs it. `composer/composer` is a dev requirement, for the analysis and the tests: Composer provides its own classes to a plugin at run time, along with `symfony/console`, which `Preset` spares the reports for. `tests/Composer/DepsCommandTest.php` lays a project out as a consumer installs the package (this repository's `vendor/bin` linked, its autoloader proxied) and runs the command through `tests/Composer/run.php`, Composer's application with the plugin's commands added, since Composer activates installed packages only; `tests/Composer/PluginTest.php` covers the capability.
- `composer-dependency-analyser.php` — The shipped configuration: `Preset::for(getcwd())`. The analyser loads the project's autoloader before it and runs from the project root, so the classes resolve from the consumer's `vendor/` and `getcwd()` is the root whose `composer.json` the analyser reads too.
- `src/Preset.php` — `Preset::for($root)` returns a `Configuration` on the analyser's defaults, with the layout directories `Project::scanned()` names added as scan paths, the class names `Project::configuredClasses()` reads from `config/` force-used, the packages `Project::toolLoadedPackages()` names spared the unused report, the packages `Project::providedPackages()` names spared the shadow report in the dev-scanned paths only, the packages `Project::composerProvided()` names spared the dev-in-production or shadow report in the production directories that name them, each `Ignore` that `Settings::of()` makes applied, and the paths of `extra.bluenostrum.exclude` left out of the scan, a scoped exclusion that `composerProvided()` honours too: a file through `addPathToExclude()`, a directory, which `Settings` hands out with a trailing slash, through `addPathRegexToExclude()` with an anchored, quoted pattern, since `addPathToExclude()` realpaths the slash away and the analyser's prefix match would then exclude a sibling sharing the prefix. A setting belongs here only when it holds for every repository; one repository's difference goes in its own `composer.json`.
- `src/Project.php` — `@internal`: the project as the analyser sees it, built on plugin-composer's `Project` (`$shared`, aliased `SharedProject`), which reads `composer.json` and `extra.bluenostrum.dependency-analyser`; `at()` keeps this package's messages for a missing or unreadable `composer.json` and for one that holds no JSON object, translating the shared refusal. It adds the layout directories that exist (`bin/`, `public/`, `src/` as production code, `tests/` as dev code), the class names of the YAML, XML and NEON files under `config/`, the production packages of a tool-loaded type (`TOOL_LOADED`) read from `vendor/composer/installed.json` under `config.vendor-dir`, the packages a required bluenostrum plugin provides (`PROVIDED`: `bluenostrum/plugin-phpunit` brings `phpunit/phpunit`) that the project does not require itself, for a `composer-plugin` root the packages Composer provides at run time (`composer/composer` and what it requires, told by their PSR-4 namespaces in `installed.json`, longest first) that `bin/`, `public/` or `src/` name outside the excluded paths (told by prefix, as the analyser does, a directory's ending in a slash), read with the analyser's own `UsedSymbolExtractor` so every such ignore matches. `installed.json` is read here, not through the shared `Project::installed()`, which would refuse an unreadable list and ignore a `config.vendor-dir` outside the project (`AnalyserTest` points it at this repository's `vendor/`).
- `src/Settings.php` — `@internal`: validates the settings and throws plugin-composer's `InvalidSettings` ("weakens the dependency analysis") with every problem at once, one line each with its fix; the analyser reports a configuration file's exception as a configuration error and runs nothing. A path on its own may not cover a scanned directory whole; an error type must be one the analyser can ignore on the entry's scope, checked here so every problem is reported, not only the analyser's first. `of()` returns the ignores and the excluded paths: plugin-composer's `SharedExclusions` validates and expands `extra.bluenostrum.exclude` with the rules and messages every bluenostrum tool plugin shares, its problems following those of the ignores, and each match is made absolute, a directory's with a trailing slash.
- `src/Ignore.php` — `@internal`: one validated entry, applied to the `Configuration` through the analyser's scoped ignore methods only; it never calls `ignoreErrors()`, which ignores an error type everywhere.
- `tests/` — `ProjectTest`, `SettingsTest` (each refusal's whole message, matched from start to end, and the ignores and excluded paths valid settings make) and `PresetTest` (what the configuration ignores, through the analyser's `IgnoreList`) build projects in `TemporaryProject`. `AnalyserTest` runs the real analyser with the shipped file on a project whose `config.vendor-dir` is this repository's `vendor/`.

## Rules

- A change to what `Preset` scans, what `Settings` accepts or refuses, or a message changes every repository: update `README.md` in the same commit, and run `vendor/bin/composer-dependency-analyser --config=<this package>/composer-dependency-analyser.php` in each consumer before committing.
- No option that weakens the analysis for a whole project (`ignoreErrors()`, `disableExtensionsAnalysis()`, `disableReportingUnmatchedIgnores()`, `ignoreUnknownClasses*()`) is reachable from the settings.

## Development Standards

- PHP 8.5.12+ with strict types
- The `Bluenostrum` coding standard of `bluenostrum/plugin-phpcs`
- PHPStan level max with the shared rules of `bluenostrum/plugin-phpstan`, Psalm level 1
- Rector from `bluenostrum/plugin-rector`'s `Preset`
- Commit messages follow Conventional Commits; no AI credit in commits (enforced by the `commit-msg` hook from `bluenostrum/plugin-captainhook`)
