<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests\Composer;

use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;
use Override;

use function is_string;

/**
 * Runs what a command hands executeTty() without a terminal, keeping its standard output and its
 * error output, so a test running the command in process reads what the analyser printed, and each
 * command run with the XDEBUG_MODE it ran under.
 */
final class CapturingExecutor extends ProcessExecutor
{
    public string $output = '';

    public string $errors = '';

    /** @var list<array{string|non-empty-list<string>, string|false}> */
    public array $runs = [];

    /** @param string|non-empty-list<string> $command */
    #[Override]
    public function executeTty($command, string|null $cwd = null): int
    {
        $this->runs[] = [$command, Platform::getEnv('XDEBUG_MODE')];

        $output = '';

        $status = $this->execute($command, $output, $cwd);

        $this->output .= is_string($output) ? $output : '';

        $this->errors .= $this->getErrorOutput();

        return $status;
    }
}
