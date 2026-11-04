<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests;

use Bluenostrum\DependencyAnalyser\Project;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_encode;

use const JSON_THROW_ON_ERROR;

#[CoversClass(Project::class)]
final class ProjectTest extends TestCase
{
    /** @param list<mixed> $packages */
    private function installed(array $packages): string
    {
        return json_encode(['packages' => $packages], JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function provideRelativePaths(): iterable
    {
        yield 'plain' => ['src', 'src'];
        yield 'dotted and slashed' => ['./src/', 'src'];
        yield 'trailing dot' => ['src/.', 'src'];
        yield 'doubled slash' => ['src//Fixture', 'src/Fixture'];
        yield 'backslashes' => ['tests\\Fixture', 'tests/Fixture'];
        yield 'the root' => ['.', ''];
        yield 'empty' => ['', ''];
        yield 'absolute' => ['/tmp/src', null];
        yield 'absolute with backslashes' => ['\\tmp\\src', null];
        yield 'climbing out' => ['../shared', null];
        yield 'climbing through' => ['src/../tests', null];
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

        $project->settings(['ignore' => []]);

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

    #[DataProvider('provideRelativePaths')]
    #[TestDox('A path is taken relative to the root, or refused when absolute or climbing with ".."')]
    public function testRelative(string $path, string|null $expected): void
    {
        Assert::assertSame($expected, Project::relative($path));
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
