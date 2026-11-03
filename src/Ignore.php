<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/**
 * One entry of extra.bluenostrum-dependency-analyser.ignore, validated by Settings: error types
 * scoped to packages or extensions, to paths, or to both.
 *
 * @internal Not part of the package's API; Preset::for() is.
 */
final readonly class Ignore
{
    /**
     * @param list<ErrorType::*> $errors
     * @param list<string>       $packages
     * @param list<string>       $extensions
     * @param list<string>       $paths      absolute
     */
    public function __construct(
        private array $errors,
        private array $packages,
        private array $extensions,
        private array $paths,
    ) {
    }

    /**
     * Ignores the errors on the dependencies inside the paths, on the dependencies everywhere when
     * the entry names no path, and inside the paths for everything when it names no dependency. A
     * call given no dependency or no path ignores nothing.
     */
    public function applyTo(Configuration $configuration): void
    {
        $configuration->ignoreErrorsOnPackagesAndPaths($this->packages, $this->paths, $this->errors);

        $configuration->ignoreErrorsOnExtensionsAndPaths($this->extensions, $this->paths, $this->errors);

        if ($this->paths === []) {
            $configuration->ignoreErrorsOnPackages($this->packages, $this->errors);

            $configuration->ignoreErrorsOnExtensions($this->extensions, $this->errors);
        }

        if ($this->packages !== [] || $this->extensions !== []) {
            return;
        }

        $configuration->ignoreErrorsOnPaths($this->paths, $this->errors);
    }
}
