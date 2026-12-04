<?php

declare(strict_types=1);

use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

$fqnElimTmpDir = null;
$fqnElimFiles = [];
$fqnElimAppServiceFile = null;
$fqnElimShadowFile = null;

beforeAll(function () use (&$fqnElimTmpDir, &$fqnElimFiles, &$fqnElimAppServiceFile, &$fqnElimShadowFile) {
    $baseTmp = sys_get_temp_dir() . '/typephp_fqn_elim_' . uniqid('', true);
    mkdir($baseTmp, 0777, true);

    $realBase = realpath($baseTmp);
    $fqnElimTmpDir = str_replace('\\', '/', $realBase !== false ? $realBase : $baseTmp);

    $globalFile = $fqnElimTmpDir . '/GlobalSymbols.php';
    $otherFile = $fqnElimTmpDir . '/OtherSymbols.php';
    $localFile = $fqnElimTmpDir . '/AppLocalSymbols.php';
    $serviceFile = $fqnElimTmpDir . '/AppService.php';
    $shadowFile = $fqnElimTmpDir . '/ShadowDateTime.php';

    file_put_contents($globalFile, <<<'PHP'
<?php

declare(strict_types=1);

final class FqnElimUser
{
}

final class FqnElimConst
{
    public const STATUS_OK = 'global_ok';
    public const FLAG_A = 1;
}

enum FqnElimStatus: string
{
    case Active = 'global_active';
}
PHP);

    file_put_contents($otherFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FqnElimOther;

final class FqnElimUser
{
}

final class FqnElimConst
{
    public const STATUS_OK = 'other_ok';
    public const FLAG_A = 4;
}

enum FqnElimStatus: string
{
    case Active = 'other_active';
}
PHP);

    file_put_contents($localFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FqnElimApp;

final class FqnElimUser
{
}
PHP);

    file_put_contents($serviceFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FqnElimApp;

use FqnElimOther\FqnElimConst;
use FqnElimOther\FqnElimStatus;
use FqnElimOther\FqnElimUser;

final class AppService
{
    /**
     * @return FqnElimUser
     */
    public static function returnGlobalNew(): mixed
    {
        return new \FqnElimUser();
    }

    /**
     * @return FqnElimUser
     */
    public static function returnRelativeNew(): mixed
    {
        return new namespace\FqnElimUser();
    }

    /**
     * @return FqnElimConst::STATUS_OK
     */
    public static function returnGlobalConst(): mixed
    {
        return \FqnElimConst::STATUS_OK;
    }

    /**
     * @return FqnElimConst::STATUS_*
     */
    public static function returnGlobalConstWildcard(): mixed
    {
        return \FqnElimConst::STATUS_OK;
    }

    /**
     * @return int-mask-of<FqnElimConst::FLAG_*>
     */
    public static function returnGlobalIntMask(): int
    {
        return \FqnElimConst::FLAG_A;
    }

    /**
     * @return FqnElimStatus
     */
    public static function returnGlobalEnumCase(): mixed
    {
        return \FqnElimStatus::Active;
    }

    /**
     * @return value-of<FqnElimStatus>
     */
    public static function returnGlobalEnumValue(): string
    {
        return \FqnElimStatus::Active->value;
    }

    /**
     * @return FqnElimUser
     */
    public static function validFqnNew(): mixed
    {
        return new \FqnElimOther\FqnElimUser();
    }

    /**
     * @return \FqnElimOther\FqnElimUser
     */
    public static function validImportedNew(): mixed
    {
        return new FqnElimUser();
    }

    /**
     * @return \FqnElimApp\FqnElimUser
     */
    public static function validRelativeNew(): mixed
    {
        return new namespace\FqnElimUser();
    }

    /**
     * @return FqnElimConst::STATUS_OK
     */
    public static function validFqnConst(): mixed
    {
        return \FqnElimOther\FqnElimConst::STATUS_OK;
    }

    /**
     * @return FqnElimStatus
     */
    public static function validFqnEnum(): mixed
    {
        return \FqnElimOther\FqnElimStatus::Active;
    }

    /**
     * @return value-of<FqnElimStatus>
     */
    public static function validFqnEnumValue(): string
    {
        return \FqnElimOther\FqnElimStatus::Active->value;
    }
}
PHP);

    file_put_contents($shadowFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FqnElimShadow;

final class ShadowMaker
{
    /**
     * @return \DateTime
     */
    public static function makeLocalDateTime(): mixed
    {
        return new DateTime();
    }
}
PHP);

    $fqnElimFiles = [$globalFile, $otherFile, $localFile, $serviceFile, $shadowFile];
    $fqnElimAppServiceFile = $serviceFile;
    $fqnElimShadowFile = $shadowFile;

    $currentIncludes = Config::get()['include'] ?? [];
    $includes = \is_array($currentIncludes) ? $currentIncludes : [];
    $includes[] = $fqnElimTmpDir . '/**';

    Config::set([
        'include' => $includes,
        'eliminate_statically_proven_checks' => true,
    ]);

    require_once $globalFile;
    require_once $otherFile;
    require_once $localFile;
    require_once $serviceFile;
});

afterEach(function () {
    Config::reset();
});

afterAll(function () use (&$fqnElimTmpDir, &$fqnElimFiles) {
    Config::reset();

    foreach ($fqnElimFiles as $file) {
        if (file_exists($file)) {
            @unlink($file);
        }
    }

    if ($fqnElimTmpDir !== null) {
        @rmdir($fqnElimTmpDir);
    }
});

describe('Compile-Time Elimination with FullyQualified and Relative Class Names', function () use (&$fqnElimAppServiceFile, &$fqnElimShadowFile) {
    describe('ObjectEvaluator (new \Foo and new namespace\Foo)', function () use (&$fqnElimShadowFile) {
        test('does not eliminate return check when new \FqnElimUser() mismatches imported @return FqnElimUser', function () {
            expect(fn () => FqnElimApp\AppService::returnGlobalNew())
                ->toThrow(TypeError::class, 'FqnElimOther\FqnElimUser')
            ;
        });

        test('does not eliminate return check when new namespace\FqnElimUser() mismatches imported @return FqnElimUser', function () {
            expect(fn () => FqnElimApp\AppService::returnRelativeNew())
                ->toThrow(TypeError::class, 'FqnElimOther\FqnElimUser')
            ;
        });

        test('does not treat unimported namespaced new DateTime() as global \DateTime', function () use (&$fqnElimShadowFile) {
            $satisfied = StaticTypeEvaluator::satisfies(
                new New_(new Name('DateTime')),
                new IdentifierTypeNode('\DateTime'),
                (string) $fqnElimShadowFile,
                [],
                'FqnElimShadow'
            );

            expect($satisfied)->toBeFalse();
        });

        test('does not match FullyQualified \User against unqualified User without file context', function () {
            $satisfied = StaticTypeEvaluator::satisfies(
                new New_(new FullyQualified('User')),
                new IdentifierTypeNode('User')
            );

            expect($satisfied)->toBeFalse();
        });
    });

    describe('ConstantAndEnumEvaluator (\Foo::CONST, int-mask-of, enums, value-of)', function () {
        test('does not eliminate return check for \FqnElimConst::STATUS_OK against imported FqnElimConst::STATUS_OK', function () {
            expect(fn () => FqnElimApp\AppService::returnGlobalConst())
                ->toThrow(TypeError::class)
            ;
        });

        test('does not eliminate return check for \FqnElimConst::STATUS_OK against imported FqnElimConst::STATUS_*', function () {
            expect(fn () => FqnElimApp\AppService::returnGlobalConstWildcard())
                ->toThrow(TypeError::class)
            ;
        });

        test('does not eliminate return check for \FqnElimConst::FLAG_A against imported int-mask-of<FqnElimConst::FLAG_*>', function () {
            expect(fn () => FqnElimApp\AppService::returnGlobalIntMask())
                ->toThrow(TypeError::class)
            ;
        });

        test('does not eliminate return check for \FqnElimStatus::Active against imported FqnElimStatus', function () {
            expect(fn () => FqnElimApp\AppService::returnGlobalEnumCase())
                ->toThrow(TypeError::class, 'FqnElimOther\FqnElimStatus')
            ;
        });

        test('does not eliminate return check for \FqnElimStatus::Active->value against imported value-of<FqnElimStatus>', function () {
            expect(fn () => FqnElimApp\AppService::returnGlobalEnumValue())
                ->toThrow(TypeError::class, 'FqnElimOther\FqnElimStatus')
            ;
        });
    });

    describe('Legitimate FullyQualified and Relative matches still eliminate checks', function () use (&$fqnElimAppServiceFile) {
        test('still eliminates checks when resolved FQCNs genuinely match', function () use (&$fqnElimAppServiceFile) {
            expect(FqnElimApp\AppService::validFqnNew())->toBeInstanceOf(FqnElimOther\FqnElimUser::class);
            expect(FqnElimApp\AppService::validImportedNew())->toBeInstanceOf(FqnElimOther\FqnElimUser::class);
            expect(FqnElimApp\AppService::validRelativeNew())->toBeInstanceOf(FqnElimApp\FqnElimUser::class);
            expect(FqnElimApp\AppService::validFqnConst())->toBe('other_ok');
            expect(FqnElimApp\AppService::validFqnEnum())->toBe(FqnElimOther\FqnElimStatus::Active);
            expect(FqnElimApp\AppService::validFqnEnumValue())->toBe('other_active');

            $source = file_get_contents((string) $fqnElimAppServiceFile);
            expect($source)->toBeString();

            $transformed = StreamWrapper::transformSource((string) $source, (string) $fqnElimAppServiceFile);

            foreach (['validFqnNew', 'validImportedNew', 'validRelativeNew', 'validFqnConst', 'validFqnEnum', 'validFqnEnumValue'] as $method) {
                $pattern = '/function ' . $method . '\b.*?\{(.*?)\}/s';
                preg_match($pattern, $transformed, $matches);
                expect($matches[1] ?? null)->not->toBeNull();
                expect($matches[1])->not->toContain('checkReturn');
            }
        });
    });
});
