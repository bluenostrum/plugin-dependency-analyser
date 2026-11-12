<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests\Composer;

use Bluenostrum\DependencyAnalyser\Composer\DepsCommand;
use Bluenostrum\DependencyAnalyser\Tests\TemporaryProject;
use Composer\Console\Application;
use Composer\Factory;
use Composer\IO\BufferIO;
use Composer\Util\Platform;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function chdir;
use function dirname;
use function getcwd;
use function sprintf;
use function symlink;

use const PHP_BINARY;

/**
 * Each test lays a project out the way a consumer installs the package, borrowing this
 * repository's vendor/bin and autoloader, and runs the command in this process from its root, as
 * "composer deps" runs it, and the analyser with it in a child process.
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

    /** What the run sets: a root version for Composer, no colours, and an Xdebug mode the command turns off. */
    private const array ENVIRONMENT = [
        'COMPOSER_ROOT_VERSION' => '1.0.0',
        'NO_COLOR' => '1',
        'XDEBUG_MODE' => 'develop',
    ];

    private const array IGNORE = [
        'errors' => ['unknown-class'],
        'paths' => ['tests/Fixture'],
        'reason' => 'A fixture.',
    ];

    /** The configuration the package ships, as the analyser names the one it loads. */
    private function configuration(): string
    {
        return dirname(__DIR__, 2) . '/composer-dependency-analyser.php';
    }

    /**
     * Runs the command from the project's root in this process, as Composer would with the plugin
     * installed, the analyser's output captured, uncoloured, and the environment restored after it.
     */
    private function deps(TemporaryProject $project): Ran
    {
        $executor = new CapturingExecutor();

        $command = new DepsCommand($executor);

        $io = new BufferIO();

        $command->setApplication(new Application());

        $command->setIO($io);

        $directory = getcwd();

        $environment = [];

        foreach (self::ENVIRONMENT as $name => $value) {
            $environment[$name] = Platform::getEnv($name);

            Platform::putEnv($name, $value);
        }

        chdir($project->root);

        try {
            $command->setComposer(Factory::create($io, $project->root . '/composer.json', true, true));

            $status = new CommandTester($command)->execute([]);
        } finally {
            chdir($directory === false ? '/' : $directory);

            foreach ($environment as $name => $value) {
                $value === false ? Platform::clearEnv($name) : Platform::putEnv($name, $value);
            }
        }

        return new Ran($status, $executor->runs, $executor->output, $executor->errors, $io->getOutput());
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
        $ran = $this->deps($this->project([]));

        Assert::assertSame(1, $ran->status, $ran->output . $ran->errors . $ran->messages);

        Assert::assertStringMatchesFormat(
            "\nFound 1 unknown class!\n(unable to autoload those, so we cannot check them)\n\n"
            . "  • Acme\\Missing\n    in tests/Fixture/Uses.php:3\n\n\n(scanned 2 files in %f s)\n",
            $ran->output,
        );

        Assert::assertSame('Using config ' . $this->configuration() . "\n", $ran->errors);

        Assert::assertSame('', $ran->messages);
    }

    #[TestDox('runs the analyser on the shipped configuration with Xdebug off, passing a project whose ignores match')]
    public function testPassesAProjectWhoseIgnoresMatch(): void
    {
        $project = $this->project(['ignore' => [self::IGNORE]]);

        $ran = $this->deps($project);

        Assert::assertSame(0, $ran->status, $ran->output . $ran->errors . $ran->messages);

        Assert::assertSame(
            [
                [
                    [
                        PHP_BINARY,
                        $project->root . '/vendor/bin/composer-dependency-analyser',
                        '--config=' . dirname(__DIR__, 2) . '/src/Composer/../../composer-dependency-analyser.php',
                    ],
                    'off',
                ],
            ],
            $ran->runs,
        );

        Assert::assertStringMatchesFormat("\nNo composer issues found\n(scanned 2 files in %f s)\n", $ran->output);

        Assert::assertSame('Using config ' . $this->configuration() . "\n", $ran->errors);

        Assert::assertSame('', $ran->messages);
    }

    #[TestDox('fails without running the analyser when the settings would weaken the analysis')]
    public function testRefusesWeakenedSettings(): void
    {
        $project = $this->project(['ignore' => [['errors' => ['unknown-class'], 'paths' => ['tests']]]]);

        $ran = $this->deps($project);

        Assert::assertSame(1, $ran->status, $ran->output . $ran->errors . $ran->messages);

        Assert::assertSame('', $ran->output);

        $configuration = $this->configuration();

        Assert::assertStringMatchesFormat(
            'Using config ' . $configuration . "\n\n"
            . "Error while loading configuration from '" . $configuration . "':\n\n"
            . "Bluenostrum\\Composer\\InvalidSettings in %s\n"
            . ' > ' . $project->root . "/composer.json weakens the dependency analysis:\n"
            . '- extra.bluenostrum.dependency-analyser.ignore[0].paths holds "tests", which covers all of tests/: '
            . "name the paths inside it that need the ignore, or the packages or extensions it is about.\n"
            . '- extra.bluenostrum.dependency-analyser.ignore[0].reason must say why the analyser cannot see what '
            . "it reports: no ignore goes without one.\n\n",
            $ran->errors,
        );

        Assert::assertSame('', $ran->messages);
    }

    #[TestDox('fails naming the missing executable when the analyser is not installed')]
    public function testRequiresTheAnalyserInstalled(): void
    {
        $project = $this->project([], analyserInstalled: false);

        $ran = $this->deps($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame([], $ran->runs);

        Assert::assertSame(
            $project->root . "/vendor/bin/composer-dependency-analyser is missing: run composer install.\n",
            $ran->messages,
        );
    }
}
