<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Composer;

use Composer\Command\BaseCommand;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function is_file;
use function is_string;
use function sprintf;

use const PHP_BINARY;

/**
 * composer deps: composer-dependency-analyser on the shared configuration over the project. The
 * command line is the package's: the project adds nothing to it, so no option ignores a kind of
 * error everywhere; what a project ignores goes under extra.bluenostrum.dependency-analyser in
 * its composer.json, where Preset::for() refuses what would weaken the analysis.
 */
#[AsCommand(
    name: 'deps',
    description: 'Runs composer-dependency-analyser on the shared bluenostrum configuration',
)]
final class DepsCommand extends BaseCommand
{
    /** The configuration the package ships, which reads the project's ignores from its composer.json. */
    private const string CONFIG = __DIR__ . '/../../composer-dependency-analyser.php';

    /** @param ProcessExecutor|null $executor What runs the analyser; Composer's own, writing to the IO, when null. */
    public function __construct(private readonly ProcessExecutor|null $executor = null)
    {
        parent::__construct();
    }

    /** The analyser executable under Composer's bin directory. */
    private function binary(mixed $binDir): string
    {
        return (is_string($binDir) ? $binDir : 'vendor/bin') . '/composer-dependency-analyser';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $analyser = $this->binary($this->requireComposer()->getConfig()->get('bin-dir'));

        if (! is_file($analyser)) {
            $this->getIO()->writeError(sprintf('<error>%s is missing: run composer install.</error>', $analyser));

            return Command::FAILURE;
        }

        Platform::putEnv('XDEBUG_MODE', 'off');

        return ($this->executor ?? new ProcessExecutor($this->getIO()))->executeTty(
            [PHP_BINARY, $analyser, '--config=' . self::CONFIG],
        );
    }
}
