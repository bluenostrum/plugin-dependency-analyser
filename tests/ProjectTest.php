<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests;

use Bluenostrum\DependencyAnalyser\Project;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function chmod;
use function json_encode;
use function symlink;

use const JSON_THROW_ON_ERROR;

#[CoversClass(Project::class)]
final class ProjectTest extends TestCase
{
    /** @param list<mixed> $packages */
    private function installed(array $packages): string
    {
        return json_encode(['packages' => $packages], JSON_THROW_ON_ERROR);
    }

    #[TestDox('There are no settings without the key, or without an extra object')]
    public function testHasNoSettingsWithoutTheKey(): void
    {
        $project = new TemporaryProject();

        $project->composer(['extra' => ['captainhook' => []]]);

        Assert::assertNull(Project::at($project->root)->settings());

        $project->composer(['extra' => 'bluenostrum-dependency-analyser']);

        Assert::assertNull(Project::at($project->root)->settings());

        $project->composer(['extra' => ['bluenostrum' => 'dependency-analyser']]);

        Assert::assertNull(Project::at($project->root)->settings());

        $project->composer([]);

        Assert::assertNull(Project::at($project->root)->settings());
    }

    #[TestDox('A project without config/ names no class there')]
    public function testReadsNoClassNamesWithoutConfig(): void
    {
        $project = new TemporaryProject();

        $project->composer([]);

        $project->write('src/A.php', '<?php new Acme\\Thing();');

        $project->write('services.yaml', 'services: { Acme\\Root: ~ }');

        Assert::assertSame([], Project::at($project->root)->configuredClasses());
    }

    #[TestDox('Composer provides nothing a plugin can name while it is not installed')]
    public function testReadsNothingComposerProvidesWithoutComposerInstalled(): void
    {
        $project = new TemporaryProject();

        $project->composer(['type' => 'composer-plugin']);

        $project->write('src/Plugin.php', "<?php\n\nnew \\Composer\\Factory();\n");

        Assert::assertSame([], Project::at($project->root)->composerProvided());

        $project->write('vendor/composer/installed.json', $this->installed([
            ['name' => 'composer/semver', 'autoload' => ['psr-4' => ['Composer\\' => 'src/']]],
        ]));

        Assert::assertSame([], Project::at($project->root)->composerProvided());
    }

    #[TestDox('No package counts as tool-loaded while none is installed, or the list is unreadable')]
    public function testReadsNoToolLoadedPackagesWithoutTheInstalledList(): void
    {
        $project = new TemporaryProject();

        $project->composer(['require' => ['acme/plugin' => '^1']]);

        Assert::assertSame([], Project::at($project->root)->toolLoadedPackages());

        $project->write('vendor/composer/installed.json', '{"packages": "acme/plugin"}');

        Assert::assertSame([], Project::at($project->root)->toolLoadedPackages());
    }

    #[TestDox('The class names of the YAML, XML and NEON files under config/ are read, sorted and each once')]
    public function testReadsTheClassNamesUnderConfig(): void
    {
        $project = new TemporaryProject();

        $project->composer([]);

        $project->write('config/services.yaml', <<<'YAML'
            services:
              Monolog\Logger: ~
              cache:
                class: '\Symfony\Component\Cache\Adapter\RedisAdapter'
                arguments: ["@Predis\\Client", 'redis', 'Monolog\Logger']
            YAML);

        $project->write('config/packages/mailer.yml', 'transport: Acme\\Mail\\Transport');

        $project->write('config/routes.xml', '<route controller="Acme\\Http\\Home::index"/>');

        $project->write('config/phpstan.neon', "includes:\n    - Acme\\Neon\\Extension");

        $project->write('config/bundles.php', '<?php return [Acme\\Php\\Bundle::class => true];');

        $project->write('config/notes.txt', 'Acme\\Text\\Note');

        Assert::assertSame(
            [
                'Acme\\Http\\Home',
                'Acme\\Mail\\Transport',
                'Acme\\Neon\\Extension',
                'Monolog\\Logger',
                'Predis\\Client',
                'Symfony\\Component\\Cache\\Adapter\\RedisAdapter',
            ],
            Project::at($project->root)->configuredClasses(),
        );
    }

    #[TestDox('The installed packages are read from config.vendor-dir, relative to the root or absolute')]
    public function testReadsTheInstalledPackagesFromTheVendorDirectory(): void
    {
        $project = new TemporaryProject();

        $elsewhere = new TemporaryProject();

        $installed = $this->installed([['name' => 'acme/plugin', 'type' => 'composer-plugin']]);

        $project->write('deps/composer/installed.json', $installed);

        $elsewhere->write('composer/installed.json', $installed);

        $project->composer(['require' => ['acme/plugin' => '^1'], 'config' => ['vendor-dir' => 'deps']]);

        Assert::assertSame(['acme/plugin'], Project::at($project->root)->toolLoadedPackages());

        $project->composer(['require' => ['acme/plugin' => '^1'], 'config' => ['vendor-dir' => $elsewhere->root]]);

        Assert::assertSame(['acme/plugin'], Project::at($project->root)->toolLoadedPackages());
    }

    #[TestDox('The packages a required bluenostrum plugin provides are those the project lacks itself')]
    public function testReadsTheProvidedPackages(): void
    {
        $project = new TemporaryProject();

        $project->composer(['require-dev' => ['bluenostrum/plugin-phpunit' => '^1.0']]);

        Assert::assertSame(['phpunit/phpunit'], Project::at($project->root)->providedPackages());

        $project->composer(['require' => ['bluenostrum/plugin-phpunit' => '^1.0']]);

        Assert::assertSame(['phpunit/phpunit'], Project::at($project->root)->providedPackages());

        $project->composer([
            'require-dev' => ['bluenostrum/plugin-phpunit' => '^1.0', 'phpunit/phpunit' => '^13.4'],
        ]);

        Assert::assertSame([], Project::at($project->root)->providedPackages());

        $project->composer([
            'require' => ['phpunit/phpunit' => '^13.4'],
            'require-dev' => ['bluenostrum/plugin-phpunit' => '^1.0'],
        ]);

        Assert::assertSame([], Project::at($project->root)->providedPackages());

        $project->composer(['require-dev' => ['bluenostrum/plugin-phpstan' => '^2.0'], 'require' => 'none']);

        Assert::assertSame([], Project::at($project->root)->providedPackages());

        $project->composer(['require' => ['acme/plugin' => '^1', 'acme/listed' => '^1']]);

        Assert::assertSame(
            ['acme/a', 'acme/b'],
            Project::at($project->root)->providedPackages([
                'acme/absent' => ['acme/x'],
                'acme/plugin' => ['acme/listed', 'acme/a', 'acme/b'],
            ]),
        );
    }

    #[TestDox('The settings are what extra.bluenostrum.dependency-analyser holds')]
    public function testReadsTheSettings(): void
    {
        $project = new TemporaryProject();

        $project->composer([
            'extra' => [
                'bluenostrum' => [
                    'dependency-analyser' => ['ignore' => []],
                    'exclude' => [['paths' => ['tests/Fixture'], 'reason' => 'R.']],
                ],
            ],
        ]);

        $read = Project::at($project->root);

        Assert::assertSame(['ignore' => []], $read->settings());

        Assert::assertSame($project->root . '/composer.json', $read->file());
    }

    #[TestDox('The production packages a tool loads by type are read from the installed packages')]
    public function testReadsTheToolLoadedPackages(): void
    {
        $project = new TemporaryProject();

        $project->composer([
            'require' => [
                'acme/plugin' => '^1',
                'acme/standard' => '^1',
                'acme/extension' => '^1',
                'acme/library' => '^1',
            ],
            'require-dev' => ['acme/dev-extension' => '^1'],
        ]);

        $project->write('vendor/composer/installed.json', $this->installed([
            ['name' => 'acme/unrequired', 'type' => 'composer-plugin'],
            ['name' => 'acme/library', 'type' => 'library'],
            ['name' => 'acme/standard', 'type' => 'phpcodesniffer-standard'],
            ['name' => 'acme/plugin', 'type' => 'composer-plugin'],
            ['name' => 'acme/extension', 'type' => 'phpstan-extension'],
            ['name' => 'acme/dev-extension', 'type' => 'phpstan-extension'],
            ['type' => 'composer-plugin'],
            'acme/plugin',
        ]));

        Assert::assertSame(
            ['acme/standard', 'acme/plugin', 'acme/extension'],
            Project::at($project->root)->toolLoadedPackages(),
        );
    }

    #[TestDox("A Composer plugin's production code names what Composer provides, by longest namespace prefix")]
    public function testReadsWhatComposerProvides(): void
    {
        $project = new TemporaryProject();

        $project->composer([
            'type' => 'composer-plugin',
            'require' => ['composer/semver' => '^3'],
            'require-dev' => ['composer/composer' => '^2'],
        ]);

        $project->write('vendor/composer/installed.json', $this->installed([
            ['autoload' => ['psr-4' => ['Acme\\' => 'src/']]],
            ['name' => 'symfony/process', 'autoload' => ['psr-4' => ['Symfony\\Component\\Process\\' => '']]],
            [
                'name' => 'composer/composer',
                'require' => ['php' => '^8', 'composer/semver' => '^3', 'symfony/console' => '^7'],
                'autoload' => ['psr-4' => ['' => 'fallback/', 'Composer\\' => 'src/Composer/']],
            ],
            ['name' => 'composer/semver', 'autoload' => ['psr-4' => ['Composer\\Semver\\' => 'src/']]],
            ['name' => 'symfony/console', 'autoload' => ['psr-4' => ['Symfony\\Component\\Console\\' => '']]],
        ]));

        $project->write('bin/run.php', "<?php\n\nnew \\Symfony\\Component\\Console\\Application();\n");

        $project->write('public/index.php', "<?php\n\n// Composer\\Factory, in a comment only.\nnew \\Acme\\App();\n");

        $project->write('public/view.phtml', "<?php\n\nnew \\Composer\\Factory();\n");

        $project->write('src/Plugin.php', <<<'PHP'
            <?php

            namespace Acme;

            use Composer\Plugin\PluginInterface;
            use Composer\Semver\VersionParser;
            use Symfony\Component\Console\Command\Command;
            use Symfony\Component\Process\Process;

            final class Plugin implements PluginInterface
            {
                public function run(VersionParser $parser, Command $command, Process $process): void
                {
                }
            }
            PHP);

        $project->write(
            'src/Command.php',
            "<?php\n\nnamespace Acme;\n\nfinal class Command extends \\Composer\\Command\\BaseCommand {}\n",
        );

        $project->write('src/notes.txt', 'Symfony\\Component\\Console\\Notes');

        $project->write('tests/PluginTest.php', "<?php\n\nnew \\Composer\\Factory();\n");

        Assert::assertSame(
            [
                ['package' => 'composer/composer', 'dev' => true, 'paths' => ['src']],
                ['package' => 'symfony/console', 'dev' => false, 'paths' => ['bin', 'src']],
            ],
            Project::at($project->root)->composerProvided(),
        );

        $project->composer(['type' => 'library', 'require-dev' => ['composer/composer' => '^2']]);

        Assert::assertSame([], Project::at($project->root)->composerProvided());
    }

    #[TestDox('What Composer provides is not read from an excluded path; a sibling sharing its prefix is')]
    public function testReadsWhatComposerProvidesOutsideTheExcludedPaths(): void
    {
        $project = new TemporaryProject();

        $project->composer(['type' => 'composer-plugin', 'require-dev' => ['composer/composer' => '^2']]);

        $project->write('vendor/composer/installed.json', $this->installed([
            [
                'name' => 'composer/composer',
                'require' => ['symfony/console' => '^7', 'symfony/finder' => '^7', 'symfony/process' => '^7'],
                'autoload' => ['psr-4' => ['Composer\\' => 'src/Composer/']],
            ],
            ['name' => 'symfony/console', 'autoload' => ['psr-4' => ['Symfony\\Component\\Console\\' => '']]],
            ['name' => 'symfony/finder', 'autoload' => ['psr-4' => ['Symfony\\Component\\Finder\\' => '']]],
            ['name' => 'symfony/process', 'autoload' => ['psr-4' => ['Symfony\\Component\\Process\\' => '']]],
        ]));

        $project->write('bin/run.php', "<?php\n\nnew \\Symfony\\Component\\Console\\Application();\n");

        $project->write('src/Plugin.php', "<?php\n\nnew \\Composer\\Factory();\n");

        $project->write('src/Fixture/Uses.php', "<?php\n\nnew \\Symfony\\Component\\Process\\Process([]);\n");

        $project->write('src/FixtureLoader.php', "<?php\n\nnew \\Symfony\\Component\\Console\\Input\\ArgvInput();\n");

        $project->write('src/Fixtures/Finds.php', "<?php\n\nnew \\Symfony\\Component\\Finder\\Finder();\n");

        Assert::assertSame(
            [
                ['package' => 'composer/composer', 'dev' => true, 'paths' => ['src']],
                ['package' => 'symfony/console', 'dev' => false, 'paths' => ['bin', 'src']],
                ['package' => 'symfony/finder', 'dev' => false, 'paths' => ['src']],
            ],
            Project::at($project->root)->composerProvided(
                [$project->root . '/public/', $project->root . '/src/Fixture/'],
            ),
        );
    }

    #[TestDox('An excluded directory is not entered, so one that cannot be opened fails nothing')]
    public function testReadsWhatComposerProvidesWithoutEnteringAnExcludedDirectory(): void
    {
        $project = new TemporaryProject();

        $project->composer(['type' => 'composer-plugin', 'require-dev' => ['composer/composer' => '^2']]);

        $project->write('vendor/composer/installed.json', $this->installed([
            ['name' => 'composer/composer', 'autoload' => ['psr-4' => ['Composer\\' => 'src/Composer/']]],
        ]));

        $project->write('src/Plugin.php', "<?php\n\nnew \\Composer\\Factory();\n");

        $project->write('src/Fixture/Locked/Uses.php', "<?php\n\nnew \\Composer\\Factory();\n");

        chmod($project->root . '/src/Fixture/Locked', 0);

        Assert::assertSame(
            [['package' => 'composer/composer', 'dev' => true, 'paths' => ['src']]],
            Project::at($project->root)->composerProvided([$project->root . '/src/Fixture/']),
        );
    }

    #[TestDox('A composer.json that holds no JSON object is refused')]
    public function testRefusesAComposerJsonWithoutAnObject(): void
    {
        $project = new TemporaryProject();

        $project->write('composer.json', '"name"');

        $this->expectExceptionObject(
            new RuntimeException($project->root . '/composer.json does not hold a JSON object.'),
        );

        Project::at($project->root);
    }

    #[TestDox('A project without a readable composer.json is refused')]
    public function testRefusesAMissingComposerJson(): void
    {
        $project = new TemporaryProject();

        $this->expectExceptionObject(new RuntimeException('No readable composer.json in ' . $project->root . '.'));

        Project::at($project->root);
    }

    #[TestDox('A configuration file under config/ that cannot be read is refused, not read as naming nothing')]
    public function testRefusesAnUnreadableConfigurationFile(): void
    {
        $project = new TemporaryProject();

        $project->composer([]);

        $project->write('config/services.yaml', 'services: { Acme\\Root: ~ }');

        symlink('missing.yaml', $project->root . '/config/routes.yaml');

        $this->expectExceptionObject(new RuntimeException($project->root . '/config/routes.yaml cannot be read.'));

        Project::at($project->root)->configuredClasses();
    }

    #[TestDox('A PHP file of the production code that cannot be read is refused, not read as naming nothing')]
    public function testRefusesAnUnreadablePhpFile(): void
    {
        $project = new TemporaryProject();

        $project->composer(['type' => 'composer-plugin']);

        $project->write('src/Plugin.php', "<?php\n\nnew \\Composer\\Factory();\n");

        symlink('Missing.php', $project->root . '/src/Command.php');

        $this->expectExceptionObject(new RuntimeException($project->root . '/src/Command.php cannot be read.'));

        Project::at($project->root)->composerProvided();
    }

    #[TestDox('The layout directories that exist are scanned, tests/ as dev code')]
    public function testScansTheExistingLayoutDirectories(): void
    {
        $project = new TemporaryProject();

        $project->composer([]);

        $project->write('bin/app.php');

        $project->write('public/index.php');

        $project->write('src/A.php');

        $project->write('tests/ATest.php');

        $project->write('resources/stub.php');

        Assert::assertSame(
            ['bin' => false, 'public' => false, 'src' => false, 'tests' => true],
            Project::at($project->root)->scanned(),
        );
    }

    #[TestDox('A layout name that is a file, not a directory, is not scanned')]
    public function testSkipsALayoutNameThatIsAFile(): void
    {
        $project = new TemporaryProject();

        $project->composer([]);

        $project->write('src');

        $project->write('tests/ATest.php');

        Assert::assertSame(['tests' => true], Project::at($project->root)->scanned());
    }
}
