<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests\Composer;

use Bluenostrum\DependencyAnalyser\Composer\DepsCommand;
use Bluenostrum\DependencyAnalyser\Tests\TemporaryProject;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function dirname;
use function sprintf;
use function symlink;

use const PHP_BINARY;

/**
 * Each test lays a project out the way a consumer installs the package, borrowing this
 * repository's vendor/bin and autoloader, and runs the command from its root through
 * tests/Composer/run.php, as "composer deps" runs it.
 */
#[CoversClass(DepsCommand::class)]
final class DepsCommandTest extends TestCase
{
    private const string CODE = <<<'PHP'
        <?php

        namespace Acme;

        use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

        final class Clock
        {
            public function configuration(): Configuration
            {
                return new Configuration();
            }
        }

        PHP;

    private const array IGNORE = [
        'errors' => ['unknown-class'],
        'paths' => ['tests/Fixture'],
        'reason' => 'A fixture.',
    ];

    private function deps(TemporaryProject $project): Process
    {
        $process = new Process(
            [PHP_BINARY, __DIR__ . '/run.php', 'deps', '--no-ansi', '--no-plugins'],
            $project->root,
            ['COMPOSER' => false, 'NO_COLOR' => '1', 'XDEBUG_MODE' => 'off'],
        );

        $process->run();

        return $process;
    }

    /**
     * A project with one class the analyser passes, a fixture naming a class that does not exist,
     * and the analyser installed as a consumer has it: vendor/bin and the autoloader borrowed from
     * this repository, so the analysed classes resolve.
     *
     * @param array<string, mixed> $settings extra.bluenostrum.dependency-analyser
     */
    private function project(array $settings, bool $analyserInstalled = true): TemporaryProject
    {
        $project = new TemporaryProject();

        $project->composer([
            'name' => 'acme/app',
            'require' => ['shipmonk/composer-dependency-analyser' => '*'],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'extra' => ['bluenostrum' => ['dependency-analyser' => $settings]],
        ]);

        $project->write('src/Clock.php', self::CODE);

        $project->write('tests/Fixture/Uses.php', "<?php\n\nnew \\Acme\\Missing();\n");

        $repository = dirname(__DIR__, 2);

        $project->write(
            'vendor/autoload.php',
            sprintf("<?php\n\nreturn require '%s/vendor/autoload.php';\n", $repository),
        );

        if ($analyserInstalled) {
            symlink($repository . '/vendor/bin', $project->root . '/vendor/bin');
        }

        return $project;
    }

    #[TestDox('fails naming an unknown class outside every ignore')]
    public function testFailsAnUnknownClass(): void
    {
        $process = $this->deps($this->project([]));

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString(
            "  • Acme\\Missing\n    in tests/Fixture/Uses.php:3\n",
            $process->getOutput(),
        );
    }

    #[TestDox('passes a project whose ignores all match')]
    public function testPassesAProjectWhoseIgnoresMatch(): void
    {
        $process = $this->deps($this->project(['ignore' => [self::IGNORE]]));

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('No composer issues found', $process->getOutput());
    }

    #[TestDox('fails without running the analyser when the settings would weaken the analysis')]
    public function testRefusesWeakenedSettings(): void
    {
        $project = $this->project(['ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests']]]]);

        $process = $this->deps($project);

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString(
            $project->root . "/composer.json weakens the dependency analysis:\n"
            . '- extra.bluenostrum.dependency-analyser.ignore[0].paths holds "tests", which covers all of tests/: '
            . "name the paths inside it that need the ignore, or the packages or extensions it is about.\n"
            . '- extra.bluenostrum.dependency-analyser.ignore[0].reason must say why the analyser cannot see what '
            . 'it reports: no ignore goes without one.',
            $process->getErrorOutput(),
        );
    }

    #[TestDox('fails naming the missing executable when the analyser is not installed')]
    public function testRequiresTheAnalyserInstalled(): void
    {
        $process = $this->deps($this->project([], analyserInstalled: false));

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertStringContainsString(
            'vendor/bin/composer-dependency-analyser is missing: run composer install.',
            $process->getErrorOutput(),
        );
    }
}
