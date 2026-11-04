<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

use function array_map;

/**
 * The analyser configuration every bluenostrum repository runs with: the composer autoload paths,
 * which the analyser scans on its own, the bin/, public/ and src/ directories as production code
 * and tests/ as dev code, the classes config/ names counted as used, the production packages a
 * tool loads by type spared the unused report, the packages a required bluenostrum plugin provides
 * (PHPUnit, through bluenostrum/plugin-phpunit) spared the shadow report in dev code only, in a
 * Composer plugin the packages Composer provides at run time spared the shadow or dev-in-production
 * report in the production directories that name them, the ignores the project's composer.json
 * sets under extra.bluenostrum.dependency-analyser, and the paths it lists under
 * extra.bluenostrum.exclude left out of the scan. Everything
 * else stays at the analyser's defaults, so an ignore that matches nothing fails the run.
 */
final class Preset
{
    /** @throws InvalidSettings When the project's ignores would weaken the analysis. */
    public static function for(string $root): Configuration
    {
        $project = Project::at($root);

        ['ignores' => $ignores, 'excluded' => $excluded] = Settings::of($project);

        $configuration = new Configuration();

        $configuration->addPathsToExclude($excluded);

        $devPaths = [];

        foreach ($project->scanned() as $directory => $dev) {
            $configuration->addPathToScan($root . '/' . $directory, $dev);

            if (! $dev) {
                continue;
            }

            $devPaths[] = $root . '/' . $directory;
        }

        $configuration->addForceUsedSymbols($project->configuredClasses());

        $configuration->ignoreErrorsOnPackages($project->toolLoadedPackages(), [ErrorType::UNUSED_DEPENDENCY]);

        if ($devPaths !== []) {
            foreach ($project->providedPackages() as $package) {
                $configuration->ignoreErrorsOnPackageAndPaths($package, $devPaths, [ErrorType::SHADOW_DEPENDENCY]);
            }
        }

        foreach ($project->composerProvided($excluded) as ['package' => $package, 'dev' => $dev, 'paths' => $paths]) {
            $configuration->ignoreErrorsOnPackageAndPaths(
                $package,
                array_map(static fn (string $path): string => $root . '/' . $path, $paths),
                [$dev ? ErrorType::DEV_DEPENDENCY_IN_PROD : ErrorType::SHADOW_DEPENDENCY],
            );
        }

        foreach ($ignores as $ignore) {
            $ignore->applyTo($configuration);
        }

        return $configuration;
    }
}
