<?php

declare(strict_types=1);

use Bluenostrum\DependencyAnalyser\Preset;

// The configuration every bluenostrum repository runs the analyser with, by
// --config. The analyser loads the project's autoloader before this file and
// runs from the project root, whose composer.json holds the project's ignores.
return Preset::for((string) getcwd());
