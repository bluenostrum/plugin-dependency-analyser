<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests;

use Bluenostrum\DependencyAnalyser\Ignore;
use Bluenostrum\DependencyAnalyser\InvalidSettings;
use Bluenostrum\DependencyAnalyser\Preset;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use ShipMonk\ComposerDependencyAnalyser\Config\Ignore\IgnoreList;
use ShipMonk\ComposerDependencyAnalyser\Config\PathToScan;

use function array_map;

#[CoversClass(Preset::class)]
#[CoversClass(Ignore::class)]
final class PresetTest extends TestCase
{
    private function ignoreList(TemporaryProject $project, mixed $ignore): IgnoreList
    {
        $project->settings(['ignore' => $ignore]);

        return Preset::for($project->root)->getIgnoreList();
    }

    private function project(): TemporaryProject
    {
        $project = new TemporaryProject();

        $project->write('src/Bridge/A.php');

        $project->write('src/B.php');

        $project->write('tests/Fixture/A.php');

        $project->write('tests/BTest.php');

        return $project;
    }

    #[TestDox('Classes config/ names count as used, and production packages tools load are not reported unused')]
    public function testCountsWhatConfigurationAndToolsUse(): void
    {
        $project = $this->project();

        $project->composer(['require' => ['acme/plugin' => '^1', 'acme/library' => '^1']]);

        $project->write('config/services.yaml', "services:\n  Acme\\Logger: ~\n");

        $project->write(
            'vendor/composer/installed.json',
            '{"packages": [{"name": "acme/plugin", "type": "composer-plugin"},'
            . ' {"name": "acme/library", "type": "library"}]}',
        );

        $configuration = Preset::for($project->root);

        Assert::assertSame(['Acme\\Logger'], $configuration->getForceUsedSymbols());

        $ignores = $configuration->getIgnoreList();

        Assert::assertTrue($ignores->shouldIgnoreError('unused-dependency', null, 'acme/plugin'));

        Assert::assertFalse($ignores->shouldIgnoreError('unused-dependency', null, 'acme/library'));

        Assert::assertFalse($ignores->shouldIgnoreError('shadow-dependency', null, 'acme/plugin'));
    }

    #[TestDox('An ignore on dependencies and paths holds for those dependencies inside those paths only')]
    public function testIgnoresOnDependenciesAndPaths(): void
    {
        $project = $this->project();

        $ignores = $this->ignoreList($project, [
            [
                'errors' => ['dev-dependency-in-prod'],
                'packages' => ['acme/a'],
                'paths' => ['src/Bridge'],
                'reason' => 'Named through ::class only.',
            ],
            [
                'errors' => ['dev-dependency-in-prod'],
                'extensions' => ['ext-intl'],
                'paths' => ['src/Bridge'],
                'reason' => 'Checked with extension_loaded() first.',
            ],
        ]);

        $inside = $project->root . '/src/Bridge/A.php';

        $outside = $project->root . '/src/B.php';

        Assert::assertTrue($ignores->shouldIgnoreError('dev-dependency-in-prod', $inside, 'acme/a'));

        Assert::assertTrue($ignores->shouldIgnoreError('dev-dependency-in-prod', $inside, 'ext-intl'));

        Assert::assertFalse($ignores->shouldIgnoreError('dev-dependency-in-prod', $outside, 'acme/a'));

        Assert::assertFalse($ignores->shouldIgnoreError('dev-dependency-in-prod', $outside, 'ext-intl'));

        Assert::assertFalse($ignores->shouldIgnoreError('dev-dependency-in-prod', $inside, 'acme/other'));
    }

    #[TestDox('An ignore on extensions alone holds for those extensions everywhere')]
    public function testIgnoresOnExtensions(): void
    {
        $project = $this->project();

        $ignores = $this->ignoreList($project, [
            ['errors' => ['unused-dependency'], 'extensions' => ['ext-pgsql'], 'reason' => 'Reached through a DSN.'],
        ]);

        Assert::assertTrue($ignores->shouldIgnoreError('unused-dependency', null, 'ext-pgsql'));

        Assert::assertFalse($ignores->shouldIgnoreError('unused-dependency', null, 'ext-intl'));

        Assert::assertFalse($ignores->shouldIgnoreError('shadow-dependency', null, 'ext-pgsql'));
    }

    #[TestDox('An ignore on packages alone holds for those packages everywhere')]
    public function testIgnoresOnPackages(): void
    {
        $project = $this->project();

        $ignores = $this->ignoreList($project, [
            ['errors' => ['unused-dependency'], 'packages' => ['acme/a', 'acme/b'], 'reason' => 'Wired in YAML.'],
        ]);

        Assert::assertTrue($ignores->shouldIgnoreError('unused-dependency', null, 'acme/a'));

        Assert::assertTrue($ignores->shouldIgnoreError('unused-dependency', null, 'acme/b'));

        Assert::assertFalse($ignores->shouldIgnoreError('unused-dependency', null, 'acme/c'));
    }

    #[TestDox('An ignore on packages and extensions alone holds for both')]
    public function testIgnoresOnPackagesAndExtensions(): void
    {
        $project = $this->project();

        $ignores = $this->ignoreList($project, [
            [
                'errors' => ['shadow-dependency'],
                'packages' => ['acme/a'],
                'extensions' => ['ext-intl'],
                'reason' => 'Shipped by the host.',
            ],
        ]);

        Assert::assertTrue($ignores->shouldIgnoreError('shadow-dependency', null, 'acme/a'));

        Assert::assertTrue($ignores->shouldIgnoreError('shadow-dependency', null, 'ext-intl'));
    }

    #[TestDox('An ignore on paths alone holds inside those paths only')]
    public function testIgnoresOnPaths(): void
    {
        $project = $this->project();

        $ignores = $this->ignoreList($project, [
            ['errors' => ['unknown-class'], 'paths' => ['tests/Fixture'], 'reason' => 'Miscased on purpose.'],
        ]);

        $fixture = $project->root . '/tests/Fixture/A.php';

        Assert::assertTrue($ignores->shouldIgnoreUnknownClass('Acme\\Missing', $fixture));

        Assert::assertFalse($ignores->shouldIgnoreUnknownClass('Acme\\Missing', $project->root . '/tests/BTest.php'));
    }

    #[TestDox('Settings that weaken the analysis stop the preset')]
    public function testRefusesWeakenedSettings(): void
    {
        $project = $this->project();

        $project->settings(['ignore' => [['errors' => ['shadow-dependency'], 'packages' => ['acme/a']]]]);

        $this->expectException(InvalidSettings::class);

        Preset::for($project->root);
    }

    #[TestDox('The layout directories that exist are scanned besides the autoload paths, tests/ as dev code')]
    public function testScansTheLayoutDirectories(): void
    {
        $project = $this->project();

        $project->write('bin/app.php');

        $project->write('public/index.php');

        $project->composer([]);

        $configuration = Preset::for($project->root);

        Assert::assertSame(
            [
                [$project->root . '/bin', false],
                [$project->root . '/public', false],
                [$project->root . '/src', false],
                [$project->root . '/tests', true],
            ],
            array_map(
                static fn (PathToScan $path): array => [$path->getPath(), $path->isDev()],
                $configuration->getPathsToScan(),
            ),
        );

        Assert::assertTrue($configuration->shouldScanComposerAutoloadPaths());

        Assert::assertTrue($configuration->shouldReportUnmatchedIgnoredErrors());

        Assert::assertTrue($configuration->shouldAnalyseExtensions());

        Assert::assertFalse($configuration->getIgnoreList()->shouldIgnoreError('shadow-dependency', null, 'acme/a'));

        Assert::assertSame([], $configuration->getForceUsedSymbols());
    }

    #[TestDox('Without bluenostrum/plugin-phpunit, or without dev code, PHPUnit is spared nothing')]
    public function testSparesNothingWithoutThePluginOrDevCode(): void
    {
        $project = $this->project();

        $project->composer([]);

        $ignores = Preset::for($project->root)->getIgnoreList();

        Assert::assertFalse(
            $ignores->shouldIgnoreError('shadow-dependency', $project->root . '/tests/BTest.php', 'phpunit/phpunit'),
        );

        $production = new TemporaryProject();

        $production->write('src/A.php');

        $production->composer(['require-dev' => ['bluenostrum/plugin-phpunit' => '^1.0']]);

        $ignores = Preset::for($production->root)->getIgnoreList();

        $source = $production->root . '/src/A.php';

        Assert::assertFalse($ignores->shouldIgnoreError('shadow-dependency', $source, 'phpunit/phpunit'));

        Assert::assertFalse($ignores->shouldIgnoreError('shadow-dependency', null, 'phpunit/phpunit'));
    }

    #[TestDox('PHPUnit, which bluenostrum/plugin-phpunit provides, is no shadow dependency in dev code, only there')]
    public function testSparesWhatARequiredPluginProvidesInDevCode(): void
    {
        $project = $this->project();

        $project->composer(['require-dev' => ['bluenostrum/plugin-phpunit' => '^1.0']]);

        $ignores = Preset::for($project->root)->getIgnoreList();

        $test = $project->root . '/tests/BTest.php';

        Assert::assertTrue($ignores->shouldIgnoreError('shadow-dependency', $test, 'phpunit/phpunit'));

        $source = $project->root . '/src/B.php';

        Assert::assertFalse($ignores->shouldIgnoreError('shadow-dependency', $source, 'phpunit/phpunit'));

        Assert::assertFalse($ignores->shouldIgnoreError('unused-dependency', $test, 'phpunit/phpunit'));

        Assert::assertFalse($ignores->shouldIgnoreError('shadow-dependency', $test, 'acme/other'));
    }
}
