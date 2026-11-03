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

#[CoversClass(Project::class)]
final class ProjectTest extends TestCase
{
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

    #[TestDox('The settings are what extra.bluenostrum.dependency-analyser holds')]
    public function testReadsTheSettings(): void
    {
        $project = new TemporaryProject();

        $project->settings(['ignore' => []]);

        $read = Project::at($project->root);

        Assert::assertSame(['ignore' => []], $read->settings());

        Assert::assertSame($project->root . '/composer.json', $read->file());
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
