<?php

declare(strict_types=1);

namespace Bluenostrum\DependencyAnalyser\Tests;

use Bluenostrum\DependencyAnalyser\Ignore;
use Bluenostrum\DependencyAnalyser\InvalidSettings;
use Bluenostrum\DependencyAnalyser\Project;
use Bluenostrum\DependencyAnalyser\Settings;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

use function array_map;
use function array_replace;
use function implode;

#[CoversClass(Settings::class)]
#[CoversClass(InvalidSettings::class)]
final class SettingsTest extends TestCase
{
    private const string AT = 'extra.bluenostrum.dependency-analyser';

    private const string TYPES = 'unknown-class, unknown-function, shadow-dependency, unused-dependency, '
        . 'dev-dependency-in-prod, prod-dependency-only-in-dev';

    private const array VALID = [
        'errors' => ['shadow-dependency'],
        'packages' => ['acme/tool'],
        'reason' => 'Used from a YAML file.',
    ];

    /**
     * The valid ignore with the fields replaced.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function entry(array $fields): array
    {
        return array_replace(self::VALID, $fields);
    }

    /**
     * The directory as a project with src/, tests/Fixture/, resources/ and test/, whose composer.json
     * holds the settings.
     */
    private function project(TemporaryProject $directory, mixed $settings): Project
    {
        $directory->settings($settings);

        $directory->write('src/Generated.php');

        $directory->write('tests/Fixture/A.php');

        $directory->write('resources/stub.php');

        $directory->write('test/stub.php');

        return Project::at($directory->root);
    }

    /**
     * Settings, and the ignores they make, each as its error types, packages, extensions and paths
     * relative to the root.
     *
     * @return iterable<string, array{mixed, list<array{list<ErrorType::*>, list<string>, list<string>, list<string>}>}>
     */
    public static function provideValidSettings(): iterable
    {
        yield 'none' => [null, []];
        yield 'empty' => [[], []];
        yield 'no ignores' => [['ignore' => []], []];

        yield 'every scope' => [
            [
                'ignore' => [
                    self::VALID,
                    ['errors' => ['unused-dependency'], 'extensions' => ['ext-intl', 'ext-pgsql'], 'reason' => 'R.'],
                    [
                        'errors' => ['dev-dependency-in-prod', 'shadow-dependency'],
                        'packages' => ['acme/tool', 'acme/other'],
                        'extensions' => ['ext-intl'],
                        'paths' => ['src', './tests/Fixture/'],
                        'reason' => 'R.',
                    ],
                    [
                        'errors' => ['unknown-class', 'unknown-function'],
                        'paths' => ['tests/Fixture', 'resources', 'test'],
                        'reason' => 'R.',
                    ],
                    ['errors' => ['unknown-class'], 'paths' => ['src/Generated.php'], 'reason' => 'R.'],
                ],
            ],
            [
                [['shadow-dependency'], ['acme/tool'], [], []],
                [['unused-dependency'], [], ['ext-intl', 'ext-pgsql'], []],
                [
                    ['dev-dependency-in-prod', 'shadow-dependency'],
                    ['acme/tool', 'acme/other'],
                    ['ext-intl'],
                    ['src', 'tests/Fixture'],
                ],
                [['unknown-class', 'unknown-function'], [], [], ['tests/Fixture', 'resources', 'test']],
                [['unknown-class'], [], [], ['src/Generated.php']],
            ],
        ];
    }

    /** @return iterable<string, array{mixed, list<string>}> */
    public static function provideWeakenedSettings(): iterable
    {
        yield 'settings that are no object' => ['ignore', [self::AT . ' must be an object holding "ignore".']];

        yield 'an unknown setting' => [
            ['ignores' => []],
            [self::AT . '.ignores is no setting: the only one is "ignore".'],
        ];

        yield 'ignores that are no list' => [
            ['ignore' => ['first' => self::VALID]],
            [self::AT . '.ignore must be a list of ignores.'],
        ];

        yield 'ignores that are a string' => [['ignore' => 'all'], [self::AT . '.ignore must be a list of ignores.']];

        yield 'an ignore that is no object' => [
            ['ignore' => ['unused-dependency']],
            [self::AT . '.ignore[0] must be an object of errors, packages, extensions, paths and reason.'],
        ];

        yield 'an ignore that is an empty list' => [
            ['ignore' => [[]]],
            [self::AT . '.ignore[0] must be an object of errors, packages, extensions, paths and reason.'],
        ];

        yield 'an unknown field' => [
            ['ignore' => [[...self::VALID, 'path' => 'src']]],
            [
                self::AT . '.ignore[0].path is no setting: an ignore holds errors, packages, extensions, paths and '
                . 'reason.',
            ],
        ];

        yield 'no scope' => [
            ['ignore' => [['errors' => ['shadow-dependency'], 'reason' => 'Everywhere.']]],
            [
                self::AT . '.ignore[0] must name packages, extensions or paths: an ignore without them hides the '
                . 'errors everywhere.',
            ],
        ];

        yield 'null scopes' => [
            ['ignore' => [['errors' => ['shadow-dependency'], 'packages' => null, 'paths' => null, 'reason' => 'R.']]],
            [
                self::AT . '.ignore[0] must name packages, extensions or paths: an ignore without them hides the '
                . 'errors everywhere.',
            ],
        ];

        $malformed = [
            'missing' => null,
            'empty' => [],
            'a string' => 'unused-dependency',
            'a map' => ['a' => 'shadow-dependency'],
        ];

        foreach ($malformed as $name => $errors) {
            yield 'errors ' . $name => [
                ['ignore' => [self::entry(['errors' => $errors])]],
                [self::AT . '.ignore[0].errors must list the error types to ignore, of ' . self::TYPES . '.'],
            ];
        }

        yield 'unknown error types' => [
            ['ignore' => [self::entry(['errors' => ['shadow-dependency', 'unused', 1]])]],
            [
                self::AT . '.ignore[0].errors holds "unused", which is no error type: use ' . self::TYPES . '.',
                self::AT . '.ignore[0].errors holds a value, which is no error type: use ' . self::TYPES . '.',
            ],
        ];

        foreach (['missing' => null, 'blank' => " \t", 'a number' => 1] as $name => $reason) {
            yield 'a reason ' . $name => [
                ['ignore' => [self::entry(['reason' => $reason])]],
                [
                    self::AT . '.ignore[0].reason must say why the analyser cannot see what it reports: no ignore goes '
                    . 'without one.',
                ],
            ];
        }

        foreach (['packages', 'extensions', 'paths'] as $field) {
            foreach (['empty' => [], 'a string' => 'acme/tool', 'a map' => ['a' => 'acme/tool']] as $name => $names) {
                yield $field . ' ' . $name => [
                    ['ignore' => [[...self::VALID, $field => $names]]],
                    [self::AT . '.ignore[0].' . $field . ' must list at least one name.'],
                ];
            }

            foreach (['an empty name' => ['acme/tool', ''], 'a number' => [1, 2]] as $name => $names) {
                yield $field . ' with ' . $name => [
                    ['ignore' => [[...self::VALID, $field => $names]]],
                    [self::AT . '.ignore[0].' . $field . ' must hold names only.'],
                ];
            }
        }

        foreach (['../shared', '/tmp/src', '.', 'src/..'] as $path) {
            yield 'the path ' . $path => [
                ['ignore' => [['errors' => ['unknown-class'], 'paths' => [$path], 'reason' => 'R.']]],
                [
                    self::AT . '.ignore[0].paths holds "' . $path . '", which is no path inside the project: name one '
                    . 'relative to the root, without "..".',
                ],
            ];
        }

        yield 'a missing path' => [
            ['ignore' => [['errors' => ['unknown-class'], 'paths' => ['src/Missing'], 'reason' => 'R.']]],
            [self::AT . '.ignore[0].paths holds "src/Missing", which does not exist.'],
        ];

        foreach (['src' => 'src', './tests/' => 'tests', 'src/' => 'src'] as $path => $root) {
            yield 'a path alone covering ' . $path => [
                ['ignore' => [['errors' => ['unknown-class'], 'paths' => [$path], 'reason' => 'R.']]],
                [
                    self::AT . '.ignore[0].paths holds "' . $path . '", which covers all of ' . $root . '/: name the '
                    . 'paths inside it that need the ignore, or the packages or extensions it is about.',
                ],
            ];
        }

        foreach (['unused-dependency', 'prod-dependency-only-in-dev'] as $error) {
            yield $error . ' on paths' => [
                ['ignore' => [self::entry(['errors' => [$error], 'paths' => ['src/Fixture']])]],
                [
                    self::AT . '.ignore[0].errors holds "' . $error . '", which the analyser reports on a '
                    . 'dependency as a whole: drop the paths.',
                ],
            ];
        }

        foreach (['packages' => 'acme/tool', 'extensions' => 'ext-intl'] as $field => $name) {
            foreach (['unknown-class', 'unknown-function'] as $error) {
                yield $error . ' on ' . $field => [
                    ['ignore' => [['errors' => [$error], $field => [$name], 'reason' => 'R.']]],
                    [
                        self::AT . '.ignore[0].errors holds "' . $error . '", which belongs to no dependency: scope '
                        . 'it to paths alone.',
                    ],
                ];
            }
        }

        yield 'an ignore after one that is no object' => [
            ['ignore' => ['all', ['errors' => ['shadow-dependency'], 'packages' => ['acme/tool']]]],
            [
                self::AT . '.ignore[0] must be an object of errors, packages, extensions, paths and reason.',
                self::AT . '.ignore[1].reason must say why the analyser cannot see what it reports: no ignore goes '
                . 'without one.',
            ],
        ];

        yield 'a setting after ignore' => [
            ['ignore' => [], 'strict' => false],
            [self::AT . '.strict is no setting: the only one is "ignore".'],
        ];

        yield 'every problem of every path' => [
            [
                'ignore' => [
                    ['errors' => ['unknown-class'], 'paths' => ['../a', 'src/Missing', 'src', '/b'], 'reason' => 'R.'],
                ],
            ],
            [
                self::AT . '.ignore[0].paths holds "../a", which is no path inside the project: name one relative '
                . 'to the root, without "..".',
                self::AT . '.ignore[0].paths holds "src/Missing", which does not exist.',
                self::AT . '.ignore[0].paths holds "src", which covers all of src/: name the paths inside it that '
                . 'need the ignore, or the packages or extensions it is about.',
                self::AT . '.ignore[0].paths holds "/b", which is no path inside the project: name one relative '
                . 'to the root, without "..".',
            ],
        ];

        yield 'a symbol error after a dependency error' => [
            ['ignore' => [self::entry(['errors' => ['shadow-dependency', 'unknown-class']])]],
            [
                self::AT . '.ignore[0].errors holds "unknown-class", which belongs to no dependency: scope it to '
                . 'paths alone.',
            ],
        ];

        yield 'every problem of every ignore at once' => [
            [
                'ignore' => [
                    self::VALID,
                    ['errors' => ['unused-dependency'], 'paths' => ['src'], 'reason' => ''],
                    self::VALID,
                    ['errors' => [], 'extensions' => ['ext-intl'], 'reason' => 'R.'],
                ],
            ],
            [
                self::AT . '.ignore[1].errors holds "unused-dependency", which the analyser reports on a '
                . 'dependency as a whole: drop the paths.',
                self::AT . '.ignore[1].paths holds "src", which covers all of src/: name the paths inside it that '
                . 'need the ignore, or the packages or extensions it is about.',
                self::AT . '.ignore[1].reason must say why the analyser cannot see what it reports: no ignore goes '
                . 'without one.',
                self::AT . '.ignore[3].errors must list the error types to ignore, of ' . self::TYPES . '.',
            ],
        ];
    }

    /** @param list<string> $problems */
    #[DataProvider('provideWeakenedSettings')]
    #[TestDox('Settings that weaken the analysis are refused with every problem: $_dataName')]
    public function testRefusesWeakenedSettings(mixed $settings, array $problems): void
    {
        $directory = new TemporaryProject();

        $project = $this->project($directory, $settings);

        $this->expectExceptionObject(new InvalidSettings(
            $project->file() . " weakens the dependency analysis:\n- " . implode("\n- ", $problems),
        ));

        Settings::of($project);
    }

    /** @param list<array{list<ErrorType::*>, list<string>, list<string>, list<string>}> $ignores */
    #[DataProvider('provideValidSettings')]
    #[TestDox('Scoped ignores with a reason are taken: $_dataName')]
    public function testTakesScopedIgnores(mixed $settings, array $ignores): void
    {
        $directory = new TemporaryProject();

        $expected = [];

        foreach ($ignores as [$errors, $packages, $extensions, $paths]) {
            $expected[] = new Ignore(
                $errors,
                $packages,
                $extensions,
                array_map(static fn (string $path): string => $directory->root . '/' . $path, $paths),
            );
        }

        Assert::assertEquals($expected, Settings::of($this->project($directory, $settings)));
    }
}
