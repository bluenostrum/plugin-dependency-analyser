<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser;

use RuntimeException;

use function implode;
use function sprintf;

/**
 * Thrown by Preset::for() when the project's composer.json would weaken the analysis, with every
 * problem at once, one line each with its fix. The analyser reports it as a configuration error
 * and runs nothing.
 */
final class InvalidSettings extends RuntimeException
{
    /** @param non-empty-list<string> $problems */
    public static function of(string $file, array $problems): self
    {
        return new self(sprintf(
            "%s weakens the dependency analysis:\n- %s",
            $file,
            implode("\n- ", $problems),
        ));
    }
}
