<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function bin2hex;
use function chmod;
use function dirname;
use function file_put_contents;
use function is_dir;
use function json_encode;
use function mkdir;
use function random_bytes;
use function realpath;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/** A throwaway project directory, removed with the object. */
final readonly class TemporaryProject
{
    public string $root;

    public function __construct()
    {
        $directory = sprintf('%s/plugin-dependency-analyser-%s', sys_get_temp_dir(), bin2hex(random_bytes(8)));

        mkdir($directory);

        $root = realpath($directory);

        if ($root === false) {
            throw new RuntimeException(sprintf('Could not resolve %s.', $directory));
        }

        $this->root = $root;
    }

    /** Removes the project, first opening every directory a test locked. */
    public function __destruct()
    {
        $directories = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($directories as $directory) {
            if (! $directory instanceof SplFileInfo || ! $directory->isDir() || $directory->isLink()) {
                continue;
            }

            chmod($directory->getPathname(), 0o700);
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }

            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->root);
    }

    /** @param array<string, mixed> $composer */
    public function composer(array $composer): void
    {
        $this->write('composer.json', json_encode($composer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Writes composer.json with the settings under extra.bluenostrum.dependency-analyser. */
    public function settings(mixed $settings): void
    {
        $this->composer(['extra' => ['bluenostrum' => ['dependency-analyser' => $settings]]]);
    }

    public function write(string $file, string $content = '<?php'): void
    {
        $path = $this->root . '/' . $file;

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }

        file_put_contents($path, $content);
    }
}
