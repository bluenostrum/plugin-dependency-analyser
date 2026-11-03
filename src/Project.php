<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use RuntimeException;

use function explode;
use function file_get_contents;
use function implode;
use function is_array;
use function is_dir;
use function is_readable;
use function json_decode;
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

    public function file(): string
    {
        return $this->root . '/composer.json';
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

    /** What the key holds in the value when that is an array, else null. */
    private function value(mixed $value, string $key): mixed
    {
        return is_array($value) ? $value[$key] ?? null : null;
    }
}
