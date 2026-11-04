<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests;

use Bluenostrum\DependencyAnalyser\Preset;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function dirname;

use const PHP_BINARY;

/**
 * Runs the analyser with the shipped composer-dependency-analyser.php, from the root of a project
 * that borrows this repository's vendor directory, as a consumer runs it.
 */
#[CoversClass(Preset::class)]
final class AnalyserTest extends TestCase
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

    /** A test, which may name PHPUnit where bluenostrum/plugin-phpunit provides it. */
    private const string TEST = <<<'CODE'
        <?php

        namespace Acme;

        use PHPUnit\Framework\TestCase;

        final class ClockTest extends TestCase
        {
        }

        CODE;

    /** Production code naming PHPUnit, which stays a shadow dependency there. */
    private const string PRODUCTION_ASSERTION = <<<'CODE'
        <?php

        namespace Acme;

        use PHPUnit\Framework\Assert;

        final class Assertion extends Assert
        {
        }

        CODE;

    /** A Composer plugin's command, naming what Composer provides at run time. */
    private const string PLUGIN = <<<'CODE'
        <?php

        namespace Acme;

        use Composer\Command\BaseCommand;
        use Symfony\Component\Console\Input\InputInterface;
        use Symfony\Component\Console\Output\OutputInterface;

        final class Plugin extends BaseCommand
        {
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return 0;
            }
        }

        CODE;

    private function analyse(TemporaryProject $project): Process
    {
        $root = dirname(__DIR__);

        $process = new Process(
            [
                PHP_BINARY,
                $root . '/vendor/shipmonk/composer-dependency-analyser/bin/composer-dependency-analyser',
                '--config=' . $root . '/composer-dependency-analyser.php',
            ],
            $project->root,
            ['NO_COLOR' => '1', 'XDEBUG_MODE' => 'off'],
        );

        $process->run();

        return $process;
    }

    /**
     * @param array<string, mixed>  $settings
     * @param array<string, string> $require  required besides the analyser
     */
    private function project(array $settings, array $require = []): TemporaryProject
    {
        $project = new TemporaryProject();

        $project->composer([
            'name' => 'acme/app',
            'require' => ['shipmonk/composer-dependency-analyser' => '*', ...$require],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'config' => ['vendor-dir' => __DIR__ . '/../vendor'],
            'extra' => ['bluenostrum' => ['dependency-analyser' => $settings]],
        ]);

        $project->write('src/Clock.php', self::CODE);

        $project->write('tests/Fixture/Uses.php', "<?php\n\nnew \\Acme\\Missing();\n");

        return $project;
    }

    #[TestDox('Tests naming PHPUnit pass where bluenostrum/plugin-phpunit provides it, production code fails')]
    public function testCountsPhpUnitAsProvidedInTestsOnly(): void
    {
        $settings = [
            'ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'A fixture.']],
        ];

        $project = $this->project($settings);

        $project->composer([
            'name' => 'acme/app',
            'require' => ['shipmonk/composer-dependency-analyser' => '*'],
            'require-dev' => ['bluenostrum/plugin-phpunit' => '*'],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'config' => ['vendor-dir' => __DIR__ . '/../vendor'],
            'extra' => ['bluenostrum' => ['dependency-analyser' => $settings]],
        ]);

        $project->write('tests/ClockTest.php', self::TEST);

        $process = $this->analyse($project);

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        $project->write('src/Assertion.php', self::PRODUCTION_ASSERTION);

        $process = $this->analyse($project);

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('phpunit/phpunit', $process->getOutput());
    }

    #[TestDox('A Composer plugin names what Composer provides at run time without an ignore; a library may not')]
    public function testCountsWhatComposerProvidesInAPluginOnly(): void
    {
        $settings = [
            'ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'A fixture.']],
        ];

        $project = $this->project($settings);

        $project->write('src/Plugin.php', self::PLUGIN);

        $composer = [
            'name' => 'acme/plugin',
            'type' => 'composer-plugin',
            'require' => ['shipmonk/composer-dependency-analyser' => '*'],
            'require-dev' => ['composer/composer' => '*'],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'config' => ['vendor-dir' => __DIR__ . '/../vendor'],
            'extra' => ['bluenostrum' => ['dependency-analyser' => $settings]],
        ];

        $project->composer($composer);

        $process = $this->analyse($project);

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        $composer['type'] = 'library';

        $project->composer($composer);

        $process = $this->analyse($project);

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('composer/composer', $process->getOutput());

        Assert::assertStringContainsString('symfony/console', $process->getOutput());
    }

    #[TestDox('An unknown class outside every ignore fails the run')]
    public function testFailsAnUnknownClass(): void
    {
        $process = $this->analyse($this->project([]));

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString(
            "Found 1 unknown class!\n(unable to autoload those, so we cannot check them)\n\n"
            . "  • Acme\\Missing\n    in tests/Fixture/Uses.php:3\n",
            $process->getOutput(),
        );
    }

    #[TestDox('An ignore that matches nothing fails the run, as the analyser does by default')]
    public function testFailsAnUnmatchedIgnore(): void
    {
        $project = $this->project([
            'ignore' => [
                ['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'A fixture.'],
                ['errors' => ['unknown-class'], 'paths' => ['src/Clock.php'], 'reason' => 'Nothing to hide.'],
            ],
        ]);

        $process = $this->analyse($project);

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString(
            "Some ignored issues never occurred:\n"
            . " • Error 'unknown-class' was ignored for path 'src/Clock.php', but it was never applied.\n",
            $process->getOutput(),
        );
    }

    #[TestDox('A required package nothing uses fails the run')]
    public function testFailsAnUnusedPackage(): void
    {
        $project = $this->project(
            ['ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'A fixture.']]],
            ['symfony/process' => '*'],
        );

        $process = $this->analyse($project);

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('symfony/process', $process->getOutput());
    }

    #[TestDox('An unknown class in an excluded path no longer fails the run; in a sibling sharing its prefix it does')]
    public function testPassesAnUnknownClassInAnExcludedPath(): void
    {
        $project = $this->project([]);

        $project->composer([
            'name' => 'acme/app',
            'require' => ['shipmonk/composer-dependency-analyser' => '*'],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'config' => ['vendor-dir' => __DIR__ . '/../vendor'],
            'extra' => [
                'bluenostrum' => ['exclude' => [['paths' => ['tests/Fixture'], 'reason' => 'Names missing classes.']]],
            ],
        ]);

        $project->write(
            'tests/FixtureTest.php',
            "<?php\n\nnew \\ShipMonk\\ComposerDependencyAnalyser\\Config\\Configuration();\n",
        );

        $process = $this->analyse($project);

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('No composer issues found', $process->getOutput());

        $project->write('tests/FixtureTest.php', "<?php\n\nnew \\Acme\\Missing();\n");

        $process = $this->analyse($project);

        Assert::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString(
            "  • Acme\\Missing\n    in tests/FixtureTest.php:3\n",
            $process->getOutput(),
        );
    }

    #[TestDox('A project whose ignores all match passes')]
    public function testPassesAProjectWhoseIgnoresMatch(): void
    {
        $project = $this->project([
            'ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'A fixture.']],
        ]);

        $process = $this->analyse($project);

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('No composer issues found', $process->getOutput());
    }

    #[TestDox('A package only config/ names, and one a tool loads, pass as used without an ignore')]
    public function testPassesPackagesConfigurationAndToolsUse(): void
    {
        $project = $this->project(
            ['ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'A fixture.']]],
            ['phpstan/phpstan-strict-rules' => '*', 'symfony/process' => '*'],
        );

        $project->write('config/services.yaml', "services:\n  Symfony\\Component\\Process\\Process: ~\n");

        $process = $this->analyse($project);

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        Assert::assertStringContainsString('No composer issues found', $process->getOutput());
    }

    #[TestDox('A Composer plugin passes when only an excluded path names a package Composer provides')]
    public function testPassesWhatOnlyAnExcludedPathOfAPluginNames(): void
    {
        $project = $this->project([]);

        $project->write('src/Plugin.php', self::PLUGIN);

        $project->write('tests/Clock.php');

        $project->write('src/Fixture/Runs.php', "<?php\n\nnew \\Symfony\\Component\\Process\\Process([]);\n");

        $project->composer([
            'name' => 'acme/plugin',
            'type' => 'composer-plugin',
            'require' => ['shipmonk/composer-dependency-analyser' => '*'],
            'require-dev' => ['composer/composer' => '*'],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'config' => ['vendor-dir' => __DIR__ . '/../vendor'],
            'extra' => [
                'bluenostrum' => [
                    'exclude' => [['paths' => ['tests/Fixture', 'src/Fixture'], 'reason' => 'Fixtures.']],
                ],
            ],
        ]);

        $process = $this->analyse($project);

        Assert::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[TestDox('Settings that weaken the analysis stop the run as a configuration error')]
    public function testStopsOnWeakenedSettings(): void
    {
        $project = $this->project(['ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests']]]]);

        $process = $this->analyse($project);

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
}
