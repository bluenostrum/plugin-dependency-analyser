<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/**
 * The analyser configuration every bluenostrum repository runs with: the composer autoload paths,
 * which the analyser scans on its own, the bin/, public/ and src/ directories as production code
 * and tests/ as dev code, the classes config/ names counted as used, the production packages a
 * tool loads by type spared the unused report, and the ignores the project's composer.json sets
 * under extra.bluenostrum.dependency-analyser. Everything else stays at the analyser's defaults,
 * so an ignore that matches nothing fails the run.
 */
final class Preset
{
    /** @throws InvalidSettings When the project's ignores would weaken the analysis. */
    public static function for(string $root): Configuration
    {
        $project = Project::at($root);

        $ignores = Settings::of($project);

        $configuration = new Configuration();

        foreach ($project->scanned() as $directory => $dev) {
            $configuration->addPathToScan($root . '/' . $directory, $dev);
        }

        $configuration->addForceUsedSymbols($project->configuredClasses());

        $configuration->ignoreErrorsOnPackages($project->toolLoadedPackages(), [ErrorType::UNUSED_DEPENDENCY]);

        foreach ($ignores as $ignore) {
            $ignore->applyTo($configuration);
        }

        return $configuration;
    }
}
