<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_keys;
use function array_unique;
use function explode;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_readable;
use function is_string;
use function json_decode;
use function ltrim;
use function preg_match_all;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;

/**
 * The project the analyser runs on: its composer.json and the directories of the standard layout
 * the analysis scans.
 *
 * @internal Not part of the package's API; Preset::for() is.
 */
final readonly class Project
{
    /** The layout directories scanned whenever they exist, with whether they hold dev code. */
    private const array SCANNED = [
        'bin' => false,
        'public' => false,
        'src' => false,
        'tests' => true,
    ];

    /** The configuration files under config/ whose class names count as used. */
    private const array CONFIGURATION = ['yaml', 'yml', 'xml', 'neon'];

    /** A namespaced class name: two or more segments, split by one backslash or a doubled one. */
    private const string CLASS_NAME = '/\\\\{0,2}(?:[A-Za-z_][A-Za-z0-9_]*\\\\{1,2})+[A-Za-z_][A-Za-z0-9_]*/';

    /**
     * The packages a bluenostrum plugin requires so its users need not: a project that requires the
     * plugin uses them in its tests without listing them itself.
     */
    private const array PROVIDED = ['bluenostrum/plugin-phpunit' => ['phpunit/phpunit']];

    /** The package types a tool loads, which code never names. */
    private const array TOOL_LOADED = ['composer-plugin', 'phpcodesniffer-standard', 'phpstan-extension'];

    /** @param array<mixed> $composer */
    private function __construct(
        public string $root,
        private array $composer,
    ) {
    }

    public static function at(string $root): self
    {
        $file = $root . '/composer.json';

        $json = is_readable($file) ? file_get_contents($file) : false;

        if ($json === false) {
            throw new RuntimeException(sprintf('No readable composer.json in %s.', $root));
        }

        $composer = json_decode($json, true);

        if (! is_array($composer)) {
            throw new RuntimeException(sprintf('%s does not hold a JSON object.', $file));
        }

        return new self($root, $composer);
    }

    /**
     * The class names the YAML, XML and NEON files under config/ hold, sorted and each once, without a leading
     * backslash and with the doubled ones of a quoted YAML string folded. Service configuration
     * names classes the code never does; a name that is no class is left for the analyser to skip.
     *
     * @return list<string>
     */
    public function configuredClasses(): array
    {
        $directory = $this->root . '/config';

        if (! is_dir($directory)) {
            return [];
        }

        $classes = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! in_array($file->getExtension(), self::CONFIGURATION, true)) {
                continue;
            }

            preg_match_all(self::CLASS_NAME, (string) file_get_contents($file->getPathname()), $matches);

            foreach ($matches[0] as $name) {
                $classes[] = ltrim(str_replace('\\\\', '\\', $name), '\\');
            }
        }

        $classes = array_unique($classes);

        sort($classes);

        return $classes;
    }

    public function file(): string
    {
        return $this->root . '/composer.json';
    }

    /**
     * The installed packages of vendor/composer/installed.json; none when it is missing.
     *
     * @return array<mixed>
     */
    private function installed(): array
    {
        $file = $this->vendor() . '/composer/installed.json';

        $json = is_readable($file) ? file_get_contents($file) : false;

        if ($json === false) {
            return [];
        }

        return $this->map($this->value(json_decode($json, true), 'packages'));
    }

    /** @return array<mixed> the value when it is an array, else none */
    private function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * The packages a required bluenostrum plugin provides, of PROVIDED, that composer.json does not
     * require itself; the dev code may name them without the analyser calling them shadow
     * dependencies.
     *
     * @param array<string, list<string>> $provides the packages each plugin provides
     *
     * @return list<string>
     */
    public function providedPackages(array $provides = self::PROVIDED): array
    {
        $required = [
            ...array_keys($this->map($this->composer['require'] ?? null)),
            ...array_keys($this->map($this->composer['require-dev'] ?? null)),
        ];

        $provided = [];

        foreach ($provides as $plugin => $packages) {
            if (! in_array($plugin, $required, true)) {
                continue;
            }

            foreach ($packages as $package) {
                if (in_array($package, $required, true)) {
                    continue;
                }

                $provided[] = $package;
            }
        }

        return $provided;
    }

    /**
     * A path relative to the project root, "./src/", "src/." and "src" alike, or null when it is
     * absolute or climbs out with "..". The root itself is "".
     */
    public static function relative(string $path): string|null
    {
        $path = str_replace('\\', '/', $path);

        if (str_starts_with($path, '/')) {
            return null;
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                return null;
            }

            if ($segment === '' || $segment === '.') {
                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * The layout directories that exist, relative to the root, with whether they hold dev code.
     * The analyser scans them besides the autoload paths, and an ignore on paths alone may cover
     * none of them whole.
     *
     * @return array<string, bool>
     */
    public function scanned(): array
    {
        $scanned = [];

        foreach (self::SCANNED as $directory => $dev) {
            if (! is_dir($this->root . '/' . $directory)) {
                continue;
            }

            $scanned[$directory] = $dev;
        }

        return $scanned;
    }

    /** What extra.bluenostrum.dependency-analyser holds, or null when composer.json sets none. */
    public function settings(): mixed
    {
        return $this->value($this->value($this->composer['extra'] ?? null, 'bluenostrum'), Settings::KEY);
    }

    /** The value when it is a string, else null. */
    private function string(mixed $value): string|null
    {
        return is_string($value) ? $value : null;
    }

    /** The string the key holds in the value, or null. */
    private function text(mixed $value, string $key): string|null
    {
        return $this->string($this->value($value, $key));
    }

    /**
     * The packages composer.json requires for production whose type says a tool loads them, a
     * Composer plugin, a PHP_CodeSniffer standard or a PHPStan extension, read from the installed
     * packages; none when they are not installed.
     *
     * @return list<string>
     */
    public function toolLoadedPackages(): array
    {
        $required = array_keys($this->map($this->composer['require'] ?? null));

        $loaded = [];

        $packages = $this->installed();

        foreach (array_keys($packages) as $index) {
            $name = $this->text($packages[$index], 'name');

            if ($name === null || ! in_array($name, $required, true)) {
                continue;
            }

            if (! in_array($this->text($packages[$index], 'type'), self::TOOL_LOADED, true)) {
                continue;
            }

            $loaded[] = $name;
        }

        return $loaded;
    }

    /** What the key holds in the value when that is an array, else null. */
    private function value(mixed $value, string $key): mixed
    {
        return is_array($value) ? $value[$key] ?? null : null;
    }

    /** Composer's vendor directory: config.vendor-dir, under the root unless absolute; vendor/ by default. */
    private function vendor(): string
    {
        $directory = $this->text($this->composer['config'] ?? null, 'vendor-dir') ?? 'vendor';

        return str_starts_with($directory, '/') ? $directory : $this->root . '/' . $directory;
    }
}
