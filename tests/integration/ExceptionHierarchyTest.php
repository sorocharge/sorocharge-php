<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sorocharge\InternalErrorException;
use Sorocharge\SorochargeException;

final class ExceptionHierarchyTest extends TestCase
{
    /**
     * Every sorocharge-core SorochargeError variant, paired with the exception
     * class it must surface as. Kept in lockstep with the Rust enum by
     * scripts/check_error_mapping.py, which CI runs against the pinned core.
     *
     * @return array<string, array{string, class-string<SorochargeException>}>
     */
    public static function coreErrorVariants(): array
    {
        $variants = [
            'InvalidAddress', 'UnsupportedCredentialType', 'EmptyDelegateSigners',
            'DuplicateDelegateSigner', 'ExpiredEntry', 'UnexpectedInvocationShape',
            'AssetMismatch', 'PayerMismatch', 'AmountMismatch', 'RecipientMismatch',
            'InvalidSignature', 'NoMatchingCredentialNode', 'SigningFailed', 'XdrEncodingFailed',
            'ExpirationExceedsAllowance', 'SimulationEventsMalformed', 'UnexpectedBalanceChange',
            'ExpectedTransferMissing', 'UnsupportedSignerAddress', 'NonceGenerationFailed',
            'AmountNonPositive', 'UnsupportedNetwork',
        ];
        $cases = [];
        foreach ($variants as $variant) {
            $cases[$variant] = [$variant, 'Sorocharge\\' . $variant . 'Exception'];
        }
        return $cases;
    }

    /** @param class-string<SorochargeException> $class */
    #[DataProvider('coreErrorVariants')]
    #[Group('needs-test-hooks')]
    public function testEachCoreErrorVariantThrowsItsOwnSubclass(string $variant, string $class): void
    {
        self::assertTrue(class_exists($class), "$class is not registered");
        self::assertTrue(is_subclass_of($class, SorochargeException::class));

        try {
            \Sorocharge\Internal\throw_core_error($variant);
            self::fail("$variant did not throw");
        } catch (SorochargeException $e) {
            self::assertSame($class, $e::class);
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testSorochargeExceptionIsCatchableAsException(): void
    {
        // PHPStan reads this from the source; the test checks the class the
        // autoloader actually serves.
        // @phpstan-ignore function.alreadyNarrowedType, staticMethod.alreadyNarrowedType
        self::assertTrue(is_subclass_of(SorochargeException::class, \Exception::class));
    }

    /**
     * Callers construct these to simulate a failed verification in their own
     * tests or to rethrow; classes registered by a native extension can't be,
     * which is why the hierarchy is plain PHP.
     *
     * @param class-string<SorochargeException> $class
     */
    #[DataProvider('coreErrorVariants')]
    public function testExceptionsAreConstructibleFromPhp(string $variant, string $class): void
    {
        $previous = new \RuntimeException('cause');
        $e = new $class('custom message', 7, $previous);
        self::assertSame('custom message', $e->getMessage());
        self::assertSame(7, $e->getCode());
        self::assertSame($previous, $e->getPrevious());
    }

    #[Group('needs-test-hooks')]
    public function testRustPanicSurfacesAsInternalErrorExceptionNotACrash(): void
    {
        try {
            \Sorocharge\Internal\trigger_panic();
            self::fail('trigger_panic returned normally');
        } catch (InternalErrorException $e) {
            self::assertInstanceOf(SorochargeException::class, $e);
            self::assertStringContainsString('Rust panic', $e->getMessage());
            self::assertStringContainsString('deliberate panic', $e->getMessage());
        }

        // The process survived the panic and the extension still works.
        $this->expectException(\Sorocharge\ExpiredEntryException::class);
        \Sorocharge\Internal\throw_core_error('ExpiredEntry');
    }

    #[Group('needs-test-hooks')]
    public function testBindingLayerRejectionIsSplInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \Sorocharge\Internal\throw_core_error('NotAVariant');
    }
}
