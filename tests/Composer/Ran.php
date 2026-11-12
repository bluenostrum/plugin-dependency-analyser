<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests\Composer;

/**
 * What the command run in process left: its status, the commands it ran with their XDEBUG_MODE, the
 * analyser's output and errors, and what the command wrote.
 */
final readonly class Ran
{
    /** @param list<array{string|non-empty-list<string>, string|false}> $runs */
    public function __construct(
        public int $status,
        public array $runs,
        public string $output,
        public string $errors,
        public string $messages,
    ) {
    }
}
