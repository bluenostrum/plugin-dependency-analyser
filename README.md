# bluenostrum/plugin-dependency-analyser

The dependency analysis standard every bluenostrum repository shares, shipped as the configuration
[composer-dependency-analyser](https://github.com/shipmonk-rnd/composer-dependency-analyser) runs
with. A repository keeps no `composer-dependency-analyser.php`: its `deps` script points the
analyser at this package's, and its `composer.json` lists the few errors the analyser cannot judge.

## Installation

The package is private; declare it as a VCS repository next to the other plugins:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/bluenostrum/plugin-dependency-analyser"
    }
]
```

```bash
composer require --dev bluenostrum/plugin-dependency-analyser
```

It brings `shipmonk/composer-dependency-analyser` with it, so the repository drops its own
requirement on it. Delete `composer-dependency-analyser.php`, move its ignores into `composer.json`
(below), and point the script at the shared configuration:

```json
"scripts": {
    "deps": [
        "@putenv XDEBUG_MODE=off",
        "composer-dependency-analyser --config=vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php"
    ]
}
```

## The standard

The analyser runs on its defaults, which report shadow, unused, dev-in-production and
production-only-in-dev dependencies, unknown classes and functions, and every ignore that matches
nothing. It scans the `autoload` and `autoload-dev` paths, and also `bin/`, `public/` and `src/` as
production code and `tests/` as dev code, whichever exist, so entry points such as `bin/app.php`
and `public/index.php` need no setting.

Two kinds of use the analyser cannot see in code need no setting either:

- **Classes `config/` names.** Every class name in a YAML, XML or NEON file under `config/` counts
  as used, so a package the service configuration wires by class name, such as `Monolog\Logger` or
  `Predis\Client`, is neither unused nor only used in dev. A name that is no class is skipped.
- **Packages a tool loads.** A package `require` lists (not `require-dev`) whose type is
  `composer-plugin`, `phpcodesniffer-standard` or `phpstan-extension` is not reported unused: its
  tool loads it, and code never names it. The types come from `vendor/composer/installed.json`. If
  the code does name such a package, the analyser reports the preset's ignore as unmatched.

## Ignores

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

| Field | Holds |
|---|---|
| `errors` | The error types: `unknown-class`, `unknown-function`, `shadow-dependency`, `unused-dependency`, `dev-dependency-in-prod`, `prod-dependency-only-in-dev` |
| `packages` | Package names the errors are about |
| `extensions` | Extensions (`ext-pgsql`) the errors are about |
| `paths` | Paths, relative to the root, the errors are ignored inside; with `packages` or `extensions`, only for those |
| `reason` | Why the analyser cannot see what it reports |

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

The analyser's own options would bypass all of this. `bluenostrum/plugin-captainhook`'s `doctor`
refuses them in the `deps` script, along with a `composer-dependency-analyser.php` at the root.
