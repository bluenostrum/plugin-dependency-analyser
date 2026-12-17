# bluenostrum/plugin-dependency-analyser

A dependency analysis standard, shipped as the configuration
[composer-dependency-analyser](https://github.com/shipmonk-rnd/composer-dependency-analyser) runs
with, and the `composer deps` command that runs it. Use it two ways: return the configuration from
your own `composer-dependency-analyser.php`, or let `composer deps` run it. With the command, a
repository keeps no `composer-dependency-analyser.php` and no `deps` script: the command points the
analyser at this package's configuration, and the repository's `composer.json` lists the few errors
the analyser cannot judge.

## Before you adopt it

The package is published under the MIT licence. It is opinionated by design:

- It owns the whole configuration. A project ignores what the analyser cannot see under
  `extra.bluenostrum.dependency-analyser` in `composer.json`, each ignore scoped to packages or
  paths and with its reason, but no setting ignores an error type for the whole project.
- It works on its own: require it and run `composer deps`. With `bluenostrum/plugin-captainhook`,
  it also runs in the shared `composer verify` pipeline and git hooks.
- It needs PHP 8.6 and Composer 2.6 or later.

## Installation

```bash
composer require --dev bluenostrum/plugin-dependency-analyser
```

It brings `shipmonk/composer-dependency-analyser` with it, so the repository drops its own
requirement on it. The package is a Composer plugin; allow it in `config.allow-plugins`, through
the `bluenostrum/plugin-*` pattern that covers every bluenostrum plugin, delete
`composer-dependency-analyser.php` and the `deps` script, which the command replaces, and move the
ignores into `composer.json` (below):

```json
"config": {
    "allow-plugins": {
        "bluenostrum/plugin-*": true
    }
}
```

## The configuration on its own

The configuration is the package's `composer-dependency-analyser.php`. Return it from your own
`composer-dependency-analyser.php` at the root:

```php
<?php

declare(strict_types=1);

return require __DIR__ . '/vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php';
```

Then run the analyser from the root, which reads that file by default and is the project the
configuration takes. It reads the [settings](#settings) from `composer.json` as the command does.
`bluenostrum/plugin-captainhook`'s `doctor` refuses that root file, so use the configuration this
way only in a project without that package:

```bash
vendor/bin/composer-dependency-analyser
```

The package is a Composer plugin. To use the configuration without the command, deny the plugin in
`config.allow-plugins` (`"bluenostrum/plugin-dependency-analyser": false`): Composer installs it
without loading it.

## Usage

```bash
composer deps
```

The command runs the analyser from the repository root on the package's
`composer-dependency-analyser.php`, with Xdebug off. Nothing on the command line is the
repository's, so no option of the analyser ignores a kind of error everywhere or points it at
another `composer.json`.

## Settings

What the analyser still cannot see, such as a package a DSN selects at runtime, goes under
`extra.bluenostrum.dependency-analyser.ignore` in `composer.json`, one entry per reason:

```json
"extra": {
    "bluenostrum": {
        "dependency-analyser": {
            "ignore": [
                {
                    "errors": ["unused-dependency"],
                    "packages": ["monolog/monolog", "predis/predis"],
                    "reason": "Wired by class name in the YAML service configuration under config/."
                },
                {
                    "errors": ["unknown-class"],
                    "paths": ["tests/Fixture"],
                    "reason": "The fixtures name classes that do not exist, on purpose."
                }
            ]
        }
    }
}
```

| Setting | Holds |
|---|---|
| `ignore` | Ignores, each with its `errors`, the error types (`unknown-class`, `unknown-function`, `shadow-dependency`, `unused-dependency`, `dev-dependency-in-prod`, `prod-dependency-only-in-dev`); the `packages` names and the `extensions` (`ext-pgsql`) the errors are about; the `paths`, relative to the root, the errors are ignored inside, with `packages` or `extensions` only for those; and the `reason` the analyser cannot see what it reports |

The preset refuses, with every problem at once, settings that would weaken the analysis; the
analyser then stops with a configuration error and checks nothing:

- An ignore without `reason`, or without `packages`, `extensions` or `paths`, which would hide the
  errors everywhere.
- A path that is absolute, climbs out with `..`, does not exist, or, without `packages` or
  `extensions`, covers all of `bin/`, `public/`, `src/` or `tests/`.
- An error type the analyser cannot ignore on that scope: `unused-dependency` and
  `prod-dependency-only-in-dev` on paths, `unknown-class` and `unknown-function` on packages or
  extensions.
- A field or setting it does not know.

The analyser's own options would bypass all of this; `composer deps` passes none, and
`bluenostrum/plugin-captainhook`'s `doctor` refuses a `deps` script and a
`composer-dependency-analyser.php` at the root.

### Paths no tool checks

A path that holds no code to check, such as fixtures, generated files or a test project, goes
once under `extra.bluenostrum.exclude`, which every bluenostrum tool plugin reads, instead of once
per tool:

```json
"extra": {
    "bluenostrum": {
        "exclude": [
            {
                "paths": ["tests/Fixture", "resources/generated/*.php"],
                "reason": "Fixtures and generated code hold nothing to check."
            }
        ]
    }
}
```

Each exclusion holds `paths`, relative to the root, and the `reason` they hold no code to check.
Only `*` is a wildcard, matching any characters within one path segment, never across `/`; a `?`
or `[` stands for itself. A directory excludes what lies below it, never a sibling sharing its
name: `tests/Fixture` leaves `tests/FixtureTest.php` and `tests/Fixtures/` alone.

The analyser does not scan an excluded path at all, so its errors need no ignore, and an ignore on
paths inside it matches nothing and fails the run. In a Composer plugin, what only an excluded path
names of what Composer provides is spared nothing, since nothing there is reported.

The preset refuses, after the problems of the ignores:

- An `exclude` that is no list, an exclusion that is no object of `paths` and `reason`, one
  without either or with a field it does not know, and a path or reason that is blank.
- A path that is absolute or climbs out with `..`, is the whole project (`.`), or matches nothing.
- A path that covers a layout directory, `bin`, `public`, `src` or `tests`, one problem each:
  one that is the directory, or matches every file and directory directly inside it, dotfiles
  included (`src/*`, or `src/*.php` when `src` holds PHP files only).

## The standard

The analyser runs on its defaults, which report shadow, unused, dev-in-production and
production-only-in-dev dependencies, unknown classes and functions, and every ignore that matches
nothing. It scans the `autoload` and `autoload-dev` paths, and also `bin/`, `public/` and `src/` as
production code and `tests/` as dev code, whichever exist, so entry points such as `bin/app.php`
and `public/index.php` need no setting.

Four kinds of use the analyser cannot see in code need no setting either:

- **Classes `config/` names.** Every class name in a YAML, XML or NEON file under `config/` counts
  as used, so a package the service configuration wires by class name, such as `Monolog\Logger` or
  `Predis\Client`, is neither unused nor only used in dev. A name that is no class is skipped.
- **Packages a tool loads.** A package `require` lists (not `require-dev`) whose type is
  `composer-plugin`, `phpcodesniffer-standard` or `phpstan-extension` is not reported unused: its
  tool loads it, and code never names it. The types come from `vendor/composer/installed.json`. If
  the code does name such a package, the analyser reports the preset's ignore as unmatched.
- **Packages a bluenostrum plugin provides.** `bluenostrum/plugin-phpunit` requires
  `phpunit/phpunit` itself, so a project that requires the plugin lists no PHPUnit of its own.
  Its tests may name PHPUnit classes without a shadow-dependency report; production code naming
  them is still reported. A project that requires `phpunit/phpunit` directly gets no such
  exception, since it needs none.
- **Packages Composer provides to a plugin.** In a project of type `composer-plugin`, Composer
  runs the plugin and provides its own classes and those of the packages it requires, such as
  `symfony/console` and `symfony/process`. The plugin requires `composer-plugin-api`, keeping
  `composer/composer` in `require-dev` for the analysis and the tests, so naming those classes
  would be reported as dev-in-production or as a shadow dependency. Where `bin/`, `public/` or `src/`
  names one (a class of `composer/composer`, or of a package it requires, by the PSR-4 namespaces of
  `vendor/composer/installed.json`), that report is not made in that directory. Tests are still
  checked, as is a package `require` lists, which gets no report to spare.

## With plugin-captainhook

The package declares the command to `bluenostrum/plugin-captainhook` under
`extra.bluenostrum.plugin` of its `composer.json` (`"verify": ["deps"]`, reading the
`dependency-analyser` key), so `composer verify` and `composer ci` run it.
