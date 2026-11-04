<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

use function addcslashes;
use function array_diff;
use function array_filter;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_merge;
use function array_search;
use function file_exists;
use function glob;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function rtrim;
use function scandir;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

use const GLOB_MARK;

/**
 * The ignores of extra.bluenostrum.dependency-analyser, refused with every problem at once when
 * one would weaken the analysis: an ignore names its error types, a reason, and packages,
 * extensions or paths to scope them to; a path lies inside the project, exists, and on its own
 * covers none of the scanned roots whole. Also the paths of extra.bluenostrum.exclude, which every
 * bluenostrum tool leaves out: each entry names paths, patterns with "*" among them, and a reason;
 * each path lies inside the project, matches something, and covers neither the root nor a scanned
 * root whole.
 *
 * @internal Not part of the package's API; Preset::for() is.
 */
final class Settings
{
    public const string KEY = 'dependency-analyser';

    private const string AT = 'extra.bluenostrum.' . self::KEY;

    private const array ERROR_TYPES = [
        ErrorType::UNKNOWN_CLASS,
        ErrorType::UNKNOWN_FUNCTION,
        ErrorType::SHADOW_DEPENDENCY,
        ErrorType::UNUSED_DEPENDENCY,
        ErrorType::DEV_DEPENDENCY_IN_PROD,
        ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV,
    ];

    /** The analyser reports these on a dependency as a whole, never on a path. */
    private const array NOT_ON_PATHS = [
        ErrorType::UNUSED_DEPENDENCY,
        ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV,
    ];

    /** The analyser reports these on a symbol, which belongs to no dependency. */
    private const array NOT_ON_DEPENDENCIES = [
        ErrorType::UNKNOWN_CLASS,
        ErrorType::UNKNOWN_FUNCTION,
    ];

    private const array FIELDS = ['errors', 'packages', 'extensions', 'paths', 'reason'];

    /** The key, under extra.bluenostrum, of the paths every bluenostrum tool leaves out. */
    public const string EXCLUDE = 'exclude';

    private const string EXCLUDE_AT = 'extra.bluenostrum.' . self::EXCLUDE;

    private const array EXCLUSION_FIELDS = ['paths', 'reason'];

    private const string IGNORE_REASON = 'why the analyser cannot see what it reports: no ignore goes without one';

    private const string EXCLUSION_REASON = 'why the paths hold no code to check: no exclusion goes without one';

    /** @var list<string> */
    private array $problems = [];

    private function __construct(
        private readonly Project $project,
    ) {
    }

    /** The first scanned root the path covers whole, or null. */
    private function covered(string $relative): string|null
    {
        foreach (array_keys($this->project->scanned()) as $root) {
            if (str_starts_with($root . '/', $relative . '/')) {
                return $root;
            }
        }

        return null;
    }

    /**
     * The scanned roots the matches of one path cover whole: each one the matches hold itself, or
     * whose every entry, dotfiles included, they hold.
     *
     * @param list<string> $matched relative to the root, without a trailing slash
     *
     * @return array<int, string>
     */
    private function coveredBy(array $matched): array
    {
        return array_filter(
            array_keys($this->project->scanned()),
            fn (string $root): bool => in_array($root, $matched, true) || $this->emptiedBy($root, $matched),
        );
    }

    /**
     * Whether the matches hold every entry directly inside the scanned root, which holds one at least.
     *
     * @param list<string> $matched relative to the root, without a trailing slash
     */
    private function emptiedBy(string $root, array $matched): bool
    {
        $listing = scandir($this->project->root . '/' . $root);

        $entries = $listing === false ? [] : array_diff($listing, ['.', '..']);

        return $entries !== [] && array_diff(
            array_map(static fn (string $entry): string => $root . '/' . $entry, $entries),
            $matched,
        ) === [];
    }

    /** @return list<ErrorType::*> the known error types the entry names */
    private function errors(string $at, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            $this->problems[] = sprintf(
                '%s.errors must list the error types to ignore, of %s.',
                $at,
                implode(', ', self::ERROR_TYPES),
            );

            return [];
        }

        $errors = [];

        foreach (array_keys($value) as $index) {
            $known = array_search($value[$index], self::ERROR_TYPES, true);

            if ($known === false) {
                $this->problems[] = sprintf(
                    '%s.errors holds %s, which is no error type: use %s.',
                    $at,
                    is_string($value[$index]) ? sprintf('"%s"', $value[$index]) : 'a value',
                    implode(', ', self::ERROR_TYPES),
                );

                continue;
            }

            $errors[] = self::ERROR_TYPES[$known];
        }

        return $errors;
    }

    /**
     * The paths of extra.bluenostrum.exclude, absolute, each pattern expanded; none when composer.json
     * sets none.
     *
     * @return list<string>
     */
    private function excluded(mixed $entries): array
    {
        if ($entries === null) {
            return [];
        }

        if (! is_array($entries) || ! array_is_list($entries)) {
            $this->problems[] = sprintf(
                '%s must be a list of exclusions, each an object of paths and reason.',
                self::EXCLUDE_AT,
            );

            return [];
        }

        return array_merge([], ...array_map(
            fn (int $index, mixed $entry): array => $this->exclusion(
                sprintf('%s[%d]', self::EXCLUDE_AT, $index),
                $entry,
            ),
            array_keys($entries),
            $entries,
        ));
    }

    /**
     * The paths of an exclusion: a list of one non-blank string at least.
     *
     * @return list<string>
     */
    private function excludedPaths(string $at, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            $this->problems[] = sprintf('%s.paths must list at least one path.', $at);

            return [];
        }

        $paths = [];

        foreach ($value as $path) {
            if (! is_string($path) || trim($path) === '') {
                $this->problems[] = sprintf('%s.paths must hold paths only.', $at);

                return [];
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * The paths an entry of extra.bluenostrum.exclude matches, absolute, a directory's with a trailing
     * slash; none when it is no object.
     *
     * @return list<string>
     */
    private function exclusion(string $at, mixed $entry): array
    {
        if (! is_array($entry) || array_is_list($entry)) {
            $this->problems[] = sprintf('%s must be an object of paths and reason.', $at);

            return [];
        }

        $this->fields($at, $entry, self::EXCLUSION_FIELDS, 'an exclusion holds paths and reason');

        $paths = array_merge([], ...array_map(
            fn (string $path): array => $this->matches($at, $path),
            $this->excludedPaths($at, $entry['paths'] ?? null),
        ));

        $this->reason($at, $entry['reason'] ?? null, self::EXCLUSION_REASON);

        return $paths;
    }

    /**
     * The paths a path or pattern inside the project matches, as matches() hands them out, after
     * checking it matches something and covers no scanned root whole.
     *
     * @return list<string>
     */
    private function expanded(string $at, string $path, string $relative): array
    {
        $matches = glob(
            addcslashes($this->project->root, '*?[') . '/' . addcslashes($relative, '?['),
            GLOB_MARK,
        );

        $matches = $matches === false ? [] : $matches;

        if ($matches === []) {
            $this->problems[] = sprintf('%s.paths holds "%s", which matches nothing.', $at, $path);
        }

        $matched = array_map(
            fn (string $match): string => rtrim(substr($match, strlen($this->project->root) + 1), '/'),
            $matches,
        );

        foreach ($this->coveredBy($matched) as $root) {
            $this->problems[] = sprintf(
                '%s.paths holds "%s", which covers all of %s/: name the files or directories inside it that hold '
                . 'no code to check.',
                $at,
                $path,
                $root,
            );
        }

        return $matches;
    }

    /**
     * @param array<mixed> $entry
     * @param list<string> $known the fields the entry may hold
     */
    private function fields(string $at, array $entry, array $known, string $holds): void
    {
        foreach (array_keys($entry) as $field) {
            if (in_array($field, $known, true)) {
                continue;
            }

            $this->problems[] = sprintf('%s.%s is no setting: %s.', $at, $field, $holds);
        }
    }

    /**
     * The entry as an ignore, or null when it is no object. An entry with problems still makes one,
     * which of() never hands out: it throws on the first problem of any entry.
     */
    private function ignore(string $at, mixed $entry): Ignore|null
    {
        if (! is_array($entry) || array_is_list($entry)) {
            $this->problems[] = sprintf(
                '%s must be an object of errors, packages, extensions, paths and reason.',
                $at,
            );

            return null;
        }

        $this->fields($at, $entry, self::FIELDS, 'an ignore holds errors, packages, extensions, paths and reason');

        $onDependencies = ($entry['packages'] ?? null) !== null || ($entry['extensions'] ?? null) !== null;

        $onPaths = ($entry['paths'] ?? null) !== null;

        $errors = $this->errors($at, $entry['errors'] ?? null);

        $this->scope($at, $errors, $onDependencies, $onPaths);

        $packages = $this->names($at, 'packages', $entry['packages'] ?? null);

        $extensions = $this->names($at, 'extensions', $entry['extensions'] ?? null);

        $paths = $this->paths($at, $entry['paths'] ?? null, $onDependencies);

        $this->reason($at, $entry['reason'] ?? null, self::IGNORE_REASON);

        return new Ignore($errors, $packages, $extensions, $paths);
    }

    /** @return list<Ignore> */
    private function ignores(mixed $settings): array
    {
        if ($settings === null) {
            return [];
        }

        if (! is_array($settings)) {
            $this->problems[] = sprintf('%s must be an object holding "ignore".', self::AT);

            return [];
        }

        foreach (array_keys($settings) as $key) {
            if ($key === 'ignore') {
                continue;
            }

            $this->problems[] = sprintf('%s.%s is no setting: the only one is "ignore".', self::AT, $key);
        }

        $entries = $settings['ignore'] ?? [];

        if (! is_array($entries) || ! array_is_list($entries)) {
            $this->problems[] = sprintf('%s.ignore must be a list of ignores.', self::AT);

            return [];
        }

        $ignores = [];

        foreach (array_keys($entries) as $index) {
            $ignore = $this->ignore(sprintf('%s.ignore[%d]', self::AT, $index), $entries[$index]);

            if (! $ignore instanceof Ignore) {
                continue;
            }

            $ignores[] = $ignore;
        }

        return $ignores;
    }

    /**
     * The paths an exclusion's path or pattern matches, absolute and sorted, a directory's with a
     * trailing slash so that no sibling sharing its prefix is excluded, after checking it lies inside
     * the project, is not the project, matches something, and covers no scanned root whole. A "*"
     * matches within one segment; every other character, of the path and of the root, stands for
     * itself.
     *
     * @return list<string>
     */
    private function matches(string $at, string $path): array
    {
        $relative = Project::relative($path);

        if ($relative !== null && $relative !== '') {
            return $this->expanded($at, $path, $relative);
        }

        $this->problems[] = sprintf(
            $relative === null
                ? '%s.paths holds "%s", which is no path inside the project: name one relative to the root, '
                    . 'without "..".'
                : '%s.paths holds "%s", which is the whole project: name the files or directories in it that hold '
                    . 'no code to check.',
            $at,
            $path,
        );

        return [];
    }

    /** @return list<string> none when the entry leaves the field out */
    private function names(string $at, string $field, mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            $this->problems[] = sprintf('%s.%s must list at least one name.', $at, $field);

            return [];
        }

        $names = [];

        foreach ($value as $name) {
            if (! is_string($name) || $name === '') {
                $this->problems[] = sprintf('%s.%s must hold names only.', $at, $field);

                return [];
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * The ignores and the excluded paths, absolute, of the project's composer.json.
     *
     * @return array{ignores: list<Ignore>, excluded: list<string>}
     *
     * @throws InvalidSettings
     */
    public static function of(Project $project): array
    {
        $settings = new self($project);

        $ignores = $settings->ignores($project->settings());

        $excluded = $settings->excluded($project->exclusions());

        if ($settings->problems !== []) {
            throw InvalidSettings::of($project->file(), $settings->problems);
        }

        return ['ignores' => $ignores, 'excluded' => $excluded];
    }

    /**
     * The paths as absolute ones, after checking each lies inside the project and exists, and,
     * when the ignore names no dependency, that it covers none of the scanned roots whole.
     *
     * @return list<string>
     */
    private function paths(string $at, mixed $value, bool $onDependencies): array
    {
        $paths = [];

        foreach ($this->names($at, 'paths', $value) as $path) {
            $relative = Project::relative($path);

            if ($relative === null || $relative === '') {
                $this->problems[] = sprintf(
                    '%s.paths holds "%s", which is no path inside the project: '
                    . 'name one relative to the root, without "..".',
                    $at,
                    $path,
                );

                continue;
            }

            if (! file_exists($this->project->root . '/' . $relative)) {
                $this->problems[] = sprintf('%s.paths holds "%s", which does not exist.', $at, $path);

                continue;
            }

            $covered = $onDependencies ? null : $this->covered($relative);

            if ($covered !== null) {
                $this->problems[] = sprintf(
                    '%s.paths holds "%s", which covers all of %s/: name the paths inside it that need '
                    . 'the ignore, or the packages or extensions it is about.',
                    $at,
                    $path,
                    $covered,
                );

                continue;
            }

            $paths[] = $this->project->root . '/' . $relative;
        }

        return $paths;
    }

    /** @param string $why what the reason must say, and that nothing goes without one */
    private function reason(string $at, mixed $reason, string $why): void
    {
        if (is_string($reason) && trim($reason) !== '') {
            return;
        }

        $this->problems[] = sprintf('%s.reason must say %s.', $at, $why);
    }

    /**
     * Refuses an entry that names no scope, and the error types the analyser cannot ignore on the
     * scope the entry names.
     *
     * @param list<ErrorType::*> $errors
     */
    private function scope(string $at, array $errors, bool $onDependencies, bool $onPaths): void
    {
        if (! $onDependencies && ! $onPaths) {
            $this->problems[] = sprintf(
                '%s must name packages, extensions or paths: an ignore without them hides the errors everywhere.',
                $at,
            );
        }

        foreach ($errors as $error) {
            if ($onPaths && in_array($error, self::NOT_ON_PATHS, true)) {
                $this->problems[] = sprintf(
                    '%s.errors holds "%s", which the analyser reports on a dependency as a whole: drop the paths.',
                    $at,
                    $error,
                );
            }

            if (! $onDependencies || ! in_array($error, self::NOT_ON_DEPENDENCIES, true)) {
                continue;
            }

            $this->problems[] = sprintf(
                '%s.errors holds "%s", which belongs to no dependency: scope it to paths alone.',
                $at,
                $error,
            );
        }
    }
}
