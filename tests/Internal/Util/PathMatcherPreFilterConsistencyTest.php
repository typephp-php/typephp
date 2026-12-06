<?php

declare(strict_types=1);

namespace TypePHP\Tests\Internal\Util;

use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\PathMatcher;

afterEach(function (): void {
    Config::reset();
});

describe('PathMatcher::mayPathBeIncluded Pre-Filter Consistency with isPathIncluded', function () {
    test('permits tests/, storage/, and var/ paths when include uses wildcard globs (** or **/*.php)', function () {
        Config::set([
            'include' => ['**'],
            'exclude' => ['vendor/**'],
        ]);

        $includes = ['**'];
        $excludes = ['vendor/**'];

        $paths = [
            'tests/Unit/ExampleTest.php',
            '/app/project/tests/Feature/AuthTest.php',
            'storage/app/Plugin.php',
            'var/generated/Proxy.php',
        ];

        foreach ($paths as $path) {
            expect(PathMatcher::isPathIncluded($path, $includes, $excludes))->toBeTrue()
                ->and(PathMatcher::mayPathBeIncluded($path))->toBeTrue("Pre-filter falsely rejected wildcard-included path: {$path}")
            ;
        }
    });

    test('permits nested /tests/, /storage/, and /var/ subdirectories inside included parent roots', function () {
        $includes = ['src/**', 'modules/**'];
        $excludes = ['vendor/**', 'storage/**', 'var/**'];

        Config::set([
            'include' => $includes,
            'exclude' => $excludes,
        ]);

        $nestedIncludedPaths = [
            'src/storage/LocalAdapter.php',
            'src/var/VariableInspector.php',
            'modules/Billing/tests/InvoiceTest.php',
        ];

        foreach ($nestedIncludedPaths as $path) {
            expect(PathMatcher::isPathIncluded($path, $includes, $excludes))->toBeTrue()
                ->and(PathMatcher::mayPathBeIncluded($path))->toBeTrue("Pre-filter falsely rejected nested included path: {$path}")
            ;
        }

        expect(PathMatcher::mayPathBeIncluded('storage/logs/app.php'))->toBeFalse()
            ->and(PathMatcher::mayPathBeIncluded('var/cache/container.php'))->toBeFalse()
            ->and(PathMatcher::mayPathBeIncluded('tests/Unit/UserTest.php'))->toBeFalse()
        ;
    });

    test('does not globally reject all /Migration/ paths when an exclude pattern only targets a specific migration directory', function () {
        $includes = ['src/**', 'database/Migration/Active/**'];
        $excludes = ['vendor/**', 'database/Migration/**'];

        Config::set([
            'include' => $includes,
            'exclude' => $excludes,
        ]);

        $domainMigrationPath = 'src/Domain/Migration/MigrationRunner.php';
        expect(PathMatcher::isPathIncluded($domainMigrationPath, $includes, $excludes))->toBeTrue()
            ->and(PathMatcher::mayPathBeIncluded($domainMigrationPath))->toBeTrue()
        ;

        $activeMigrationPath = 'database/Migration/Active/V2Migration.php';
        expect(PathMatcher::isPathIncluded($activeMigrationPath, $includes, $excludes))->toBeTrue()
            ->and(PathMatcher::mayPathBeIncluded($activeMigrationPath))->toBeTrue()
        ;

        $excludedMigrationPath = 'database/Migration/Legacy/V1Migration.php';
        expect(PathMatcher::isPathIncluded($excludedMigrationPath, $includes, $excludes))->toBeFalse()
            ->and(PathMatcher::mayPathBeIncluded($excludedMigrationPath))->toBeFalse()
        ;
    });
});
