<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use Bluenostrum\Composer\Project as SharedProject;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ShipMonk\ComposerDependencyAnalyser\SymbolKind;
use ShipMonk\ComposerDependencyAnalyser\UsedSymbolExtractor;
use SplFileInfo;

use function array_any;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_dir;
use function is_readable;
use function is_string;
use function json_decode;
use function ksort;
use function ltrim;
use function preg_match_all;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strrpos;
use function substr;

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

    /** The package that runs a Composer plugin and provides its own classes and those of its requirements. */
    private const string COMPOSER = 'composer/composer';

    /** @param array<mixed> $composer */
    private function __construct(
        public string $root,
        public SharedProject $shared,
        private array $composer,
    ) {
    }

    /**
     * The project whose composer.json lies at $root, read through the shared Project, with this
     * package's own messages for a composer.json it cannot read.
     *
     * @throws RuntimeException When composer.json is missing, unreadable, or holds no JSON object.
     */
    public static function at(string $root): self
    {
        $file = $root . '/composer.json';

        if (! is_readable($file)) {
            throw new RuntimeException(sprintf('No readable composer.json in %s.', $root));
        }

        try {
            $shared = SharedProject::at($root);
        } catch (RuntimeException $runtimeException) {
            throw new RuntimeException(sprintf('%s does not hold a JSON object.', $file), 0, $runtimeException);
        }

        return new self($root, $shared, $shared->composer());
    }

    /**
     * The class-like names the PHP files under a directory of the root use, as the analyser reads them,
     * each once, leaving out the excluded paths.
     *
     * @param list<string> $excluded absolute, a directory's with a trailing slash
     *
     * @return array<string, true>
     */
    private function classesIn(string $directory, array $excluded): array
    {
        $classes = [];

        foreach ($this->filesIn($this->root . '/' . $directory, $excluded) as $file) {
            foreach ($this->classesOf($file, $excluded) as $class) {
                $classes[$class] = true;
            }
        }

        return $classes;
    }

    /**
     * The class-like names a PHP file uses, as the analyser reads them; none for any other file, nor
     * for an excluded one, told as the analyser tells it: by the excluded path's prefix, a directory's
     * ending in a slash so that a sibling sharing its name's prefix stays read.
     *
     * @param list<string> $excluded absolute, a directory's with a trailing slash
     *
     * @return list<string>
     */
    private function classesOf(SplFileInfo $file, array $excluded): array
    {
        if (
            $file->getExtension() !== 'php'
            || array_any($excluded, static fn (string $path): bool => str_starts_with($file->getPathname(), $path))
        ) {
            return [];
        }

        $symbols = new UsedSymbolExtractor($this->read($file->getPathname()))->parseUsedSymbols([]);

        return array_keys($symbols[SymbolKind::CLASSLIKE] ?? []);
    }

    /**
     * For a project of type composer-plugin, the packages Composer provides to it at run time, its
     * own and those it requires as installed, that the production layout directories name and
     * composer.json does not require for production: each with whether require-dev lists it, and the
     * directories that name it. A package is told by its PSR-4 namespaces, the longest prefix
     * deciding, so Composer\Semver\ is composer/semver and not composer/composer. The excluded paths
     * are not read, since the analyser does not scan them.
     *
     * @param list<string> $excluded absolute, a directory's with a trailing slash
     *
     * @return list<array{package: string, dev: bool, paths: list<string>}>
     */
    public function composerProvided(array $excluded = []): array
    {
        if (($this->composer['type'] ?? null) !== 'composer-plugin') {
            return [];
        }

        $prefixes = $this->namespaces($this->installedByName());

        $named = [];

        foreach (array_keys(array_filter($this->scanned(), static fn (bool $dev): bool => ! $dev)) as $directory) {
            $packages = [];

            foreach (array_keys($this->classesIn($directory, $excluded)) as $class) {
                $package = $this->packageOf($class, $prefixes);

                if ($package === null) {
                    continue;
                }

                $packages[$package] = true;
            }

            foreach (array_keys($packages) as $package) {
                $named[$package][] = $directory;
            }
        }

        ksort($named);

        $required = array_keys($this->map($this->composer['require'] ?? null));

        $requiredDev = array_keys($this->map($this->composer['require-dev'] ?? null));

        $provided = [];

        foreach ($named as $package => $paths) {
            if (in_array($package, $required, true)) {
                continue;
            }

            $provided[] = ['package' => $package, 'dev' => in_array($package, $requiredDev, true), 'paths' => $paths];
        }

        return $provided;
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

            preg_match_all(self::CLASS_NAME, $this->read($file->getPathname()), $matches);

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
        return $this->shared->file();
    }

    /**
     * The entries under a directory that are no directory to descend into, a symbolic link among
     * them, as a recursive directory iterator lists them; a directory an excluded path prefixes
     * whole is not entered, so nothing under it is listed or read.
     *
     * @param list<string> $excluded absolute, a directory's with a trailing slash
     *
     * @return iterable<SplFileInfo>
     */
    private function filesIn(string $directory, array $excluded): iterable
    {
        foreach (new FilesystemIterator($directory) as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }

            if (! $entry->isDir() || $entry->isLink()) {
                yield $entry;

                continue;
            }

            $path = $entry->getPathname() . '/';

            if (array_any($excluded, static fn (string $prefix): bool => str_starts_with($path, $prefix))) {
                continue;
            }

            yield from $this->filesIn($entry->getPathname(), $excluded);
        }
    }

    /**
     * The installed packages of vendor/composer/installed.json; none when it is missing, unreadable
     * or invalid. Read here rather than through the shared Project, which refuses an unreadable
     * list and a config.vendor-dir outside the project, where the analysis reads both as before.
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

    /**
     * The installed packages by name; those without one are left out.
     *
     * @return array<string, array<mixed>>
     */
    private function installedByName(): array
    {
        $packages = [];

        foreach ($this->installed() as $package) {
            $name = $this->text($package, 'name');

            if ($name === null || ! is_array($package)) {
                continue;
            }

            $packages[$name] = $package;
        }

        return $packages;
    }

    /** @return array<mixed> the value when it is an array, else none */
    private function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * The PSR-4 namespace prefixes of composer/composer and of the installed packages it requires,
     * each to its package.
     *
     * @param array<string, array<mixed>> $installed
     *
     * @return array<array-key, string>
     */
    private function namespaces(array $installed): array
    {
        $required = $this->map($this->value($installed[self::COMPOSER] ?? null, 'require'));

        $prefixes = [];

        foreach ($installed as $name => $package) {
            if ($name !== self::COMPOSER && ! array_key_exists($name, $required)) {
                continue;
            }

            foreach (array_keys($this->map($this->value($package['autoload'] ?? null, 'psr-4'))) as $prefix) {
                $prefixes[$prefix] = $name;
            }
        }

        return $prefixes;
    }

    /**
     * The package of the longest namespace prefix the class is in, or null when none is a package's.
     *
     * @param array<array-key, string> $prefixes
     */
    private function packageOf(string $class, array $prefixes): string|null
    {
        $namespace = $class;

        while (($end = strrpos($namespace, '\\')) !== false) {
            $namespace = substr($namespace, 0, $end);

            $package = $prefixes[$namespace . '\\'] ?? null;

            if ($package !== null) {
                return $package;
            }
        }

        return null;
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
     * The content of a file the analysis reads, refused when it cannot be read: a file left unread
     * would drop the names it uses and report the project clean.
     *
     * @throws RuntimeException When the file cannot be read.
     */
    private function read(string $path): string
    {
        $content = is_readable($path) ? file_get_contents($path) : false;

        if ($content === false) {
            throw new RuntimeException(sprintf('%s cannot be read.', $path));
        }

        return $content;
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
        return $this->shared->settings(Settings::KEY);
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
