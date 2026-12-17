# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Requires `bluenostrum/plugin-composer` `^2.0.0`, and the repository develops against the other bluenostrum plugins' public releases.

## [3.0.0] - 2026-12-17

### Added

- The package metadata names its homepage, issue tracker, source and security policy, and keywords for Packagist search.

### Changed

- Released publicly on Packagist under the MIT licence; it was proprietary.
- Every dependency installs from Packagist: the bluenostrum.com Composer repository is gone, and CI needs no private access token.
- Requires `bluenostrum/plugin-composer` `^1.2.1 || ^2.0`: 2.0.0 is the same code as 1.2.1, released under the MIT licence.

## [2.3.1] - 2026-12-11

### Changed

- Requires `bluenostrum/plugin-composer` `^1.2.0`, up from `^1.1.0`; nothing read changes.
- The repository takes the sibling plugins' PHP 8.6 releases in `require-dev`
  (`bluenostrum/plugin-captainhook` `^2.4.0`, `bluenostrum/plugin-infection` `^2.1.0`,
  `bluenostrum/plugin-phpcs` `^2.2.0`, `bluenostrum/plugin-phpstan` `^2.6.0`,
  `bluenostrum/plugin-phpunit` `^1.3.0`, `bluenostrum/plugin-rector` `^2.3.1`), and
  `symfony/console` and `symfony/process` `^8.2.1`.
- CI runs on `actions/checkout` v7 and `actions/cache` v6.

### Security

- The development requirement `composer/composer` is raised to `^2.11.4`, which fixes
  GHSA-9hpw-685q-356f and GHSA-374h-4mh9-7rpm.

## [2.3.0] - 2026-11-20

### Changed

- Requires PHP 8.6 (`^8.6`), up from 8.5.12; CI runs on 8.6.
- `composer deps` takes an optional `ProcessExecutor`, so a test runs it in process and reads the
  analyser's output; Composer's own runs the analyser otherwise. The command tests run in process,
  since coverage follows no child process, and the package is covered to the line under
  `bluenostrum/plugin-phpunit` 1.2's `composer coverage`, which `composer ci` runs.
- The production directories are walked with `DirectoryIterator` in place of
  `FilesystemIterator`, whose entries the analysis typed as possibly strings; nothing read changes.

## [2.2.1] - 2026-11-05

### Changed

- The package requires `bluenostrum/plugin-composer` and reads the project through it:
  `composer.json`, the settings, `InvalidSettings` and `extra.bluenostrum.exclude` come from the
  one copy every tool plugin shares, in place of this package's own. Every message stays as it was;
  the installed packages are still read here, from a `config.vendor-dir` inside the project or
  outside it, and an unreadable `installed.json` still spares nothing rather than failing the run.
- `composer.json` and `installed.json` values are read through `bluenostrum/plugin-composer`'s
  `Values`, which needs `^1.1`, in place of the package's own copies; nothing read changes.

### Fixed

- A PHP file the analysis reads for the packages Composer provides, or a file under `config/`
  read for class names, is refused with `<path> cannot be read.` when it cannot be read, instead
  of being read as empty and reporting the project clean.
- Reading the packages Composer provides no longer enters an excluded directory, so one that cannot
  be opened no longer fails the run, and walks the production directories without first listing
  every file in them.

## [2.2.0] - 2026-11-04

### Added

- `extra.bluenostrum.exclude`, the paths every bluenostrum tool leaves out, each entry with `paths`
  and a `reason`: the analyser does not scan them, a directory up to its boundary, so a sibling
  sharing its prefix stays scanned. A path may hold `*`, matching within one path segment; every
  other character stands for itself. The preset refuses, after the problems of the ignores and with
  every problem at once, an exclusion without a reason or with another field, and a path that is
  absolute, climbs out with `..`, is the whole project, matches nothing, or covers all of `bin/`,
  `public/`, `src/` or `tests/`, by matching the directory or everything directly inside it. What
  only an excluded path names of what Composer provides to a plugin is spared nothing, since it is
  not scanned.

## [2.1.1] - 2026-11-04

### Fixed

- Reading what a Composer plugin names no longer stops early on a file or class it skips, so its
  mutation tests pass whatever order the filesystem lists the files in, as on GitHub Actions.

## [2.1.0] - 2026-11-04

### Added

- A project of type `composer-plugin` may name in `bin/`, `public/` and `src/` what Composer
  provides at run time, `composer/composer` and the packages it requires, without a shadow or
  dev-in-production report there, so it drops its own ignores for them. Such an ignore left in
  `composer.json` now matches nothing and fails the run.

## [2.0.0] - 2026-11-04

### Added

- A project that requires `bluenostrum/plugin-phpunit` but not `phpunit/phpunit` may name PHPUnit in
  its tests without a shadow-dependency report: the plugin requires PHPUnit itself. Production code
  naming PHPUnit is still reported.

### Changed

- The package is a Composer plugin providing `composer deps`: composer-dependency-analyser on the
  package's `composer-dependency-analyser.php` over the repository Composer runs from, with Xdebug
  off. The command line is the package's, so no option of the analyser ignores a kind of error
  everywhere; a repository deletes its `deps` script and allows the plugin in
  `config.allow-plugins`. `extra.bluenostrum.plugin` declares the command and the settings key to
  `bluenostrum/plugin-captainhook`, whose `verify` and `ci` run it.
- The repository itself takes the other tools from the sibling plugins at 2.0, as its consumers
  do: the scripts and the hand-written `phpcs.xml.dist`, `phpstan.neon` and `rector.php` are gone;
  its own `deps` script stays.
- The repository runs Psalm through `bluenostrum/plugin-psalm`: `psalm.xml` is gone, and what it added to the shared configuration lives under `extra.bluenostrum.psalm` in `composer.json`. The plugin brings Psalm 7 itself, so `vimeo/psalm` leaves `require-dev`.
- The repository runs PHPUnit through `bluenostrum/plugin-phpunit`: `phpunit.xml.dist` is gone, its suites and settings live under `extra.bluenostrum.phpunit` in `composer.json`, and the plugin brings PHPUnit itself, so `phpunit/phpunit` leaves `require-dev`.

## [1.2.0] - 2026-11-03

### Added

- Every class name in a YAML, XML or NEON file under `config/` counts as used, so a package the
  service configuration wires by class name needs no ignore.
- A production package of type `composer-plugin`, `phpcodesniffer-standard` or `phpstan-extension`
  is not reported unused, since its tool loads it and code never names it.

## [1.1.0] - 2026-11-03

### Changed

- The settings move from `extra.bluenostrum-dependency-analyser` to
  `extra.bluenostrum.dependency-analyser`, beside the other bluenostrum packages' settings.

## [1.0.0] - 2026-11-03

### Added

- `composer-dependency-analyser.php`, the configuration every repository's `deps` script passes to
  composer-dependency-analyser with `--config`: the analyser's defaults, `bin/`, `public/` and
  `src/` scanned as production code and `tests/` as dev code, and the ignores the project's
  `composer.json` lists under `extra.bluenostrum-dependency-analyser.ignore`.
- The preset refuses settings that would weaken the analysis, with every problem at once: an ignore
  without a reason or a scope, a path outside the project, missing, or alone covering a scanned
  directory, an error type the analyser cannot ignore on that scope, and unknown fields.

[Unreleased]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/3.0.0...HEAD
[3.0.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.3.1...3.0.0
[2.3.1]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.3.0...2.3.1
[2.3.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.2.1...2.3.0
[2.2.1]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.1.1...2.2.0
[2.1.1]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.1.0...2.1.1
[2.1.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/2.0.0...2.1.0
[2.0.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/1.2.0...2.0.0
[1.2.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/bluenostrum/plugin-dependency-analyser/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/bluenostrum/plugin-dependency-analyser/releases/tag/1.0.0
