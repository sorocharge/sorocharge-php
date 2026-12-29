<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sorocharge\ChargeParams;
use Sorocharge\SignedEntry;
use Sorocharge\Sorocharge;
use Sorocharge\SpendingPolicy;
use Sorocharge\UnsignedEntry;
use Sorocharge\VerifiedCharge;

/**
 * Every native class wraps a Rust value that only the extension may create.
 * PHP has several ways to get an object without running the code that fills
 * that value in: `new`, ReflectionClass::newInstanceWithoutConstructor(),
 * unserialize(), clone. Each one would hand PHP either an uninitialised
 * Rust object (memory unsafety) or, for VerifiedCharge, a forged proof of
 * payment. And a writable property would let a caller read back a value the
 * Rust side never checked.
 *
 * Today all of this is refused by PHP and ext-php-rs, not by code in this
 * repo, so nothing else in the suite would notice if an ext-php-rs upgrade
 * (or a `#[derive(Default)]`) quietly allowed one. These tests pin the
 * guarantee, whatever exception type upstream chooses to refuse with.
 */
final class NativeObjectIntegrityTest extends TestCase
{
    /** @return array<string, array{class-string}> */
    public static function nativeClasses(): array
    {
        return [
            'ChargeParams' => [ChargeParams::class],
            'UnsignedEntry' => [UnsignedEntry::class],
            'SignedEntry' => [SignedEntry::class],
            'VerifiedCharge' => [VerifiedCharge::class],
            'SpendingPolicy' => [SpendingPolicy::class],
        ];
    }

    /** @return array<string, array{class-string}> */
    public static function extensionOnlyClasses(): array
    {
        $classes = self::nativeClasses();
        unset($classes['ChargeParams']);
        return $classes;
    }

    /** @return array<string, array{object}> */
    public static function nativeInstances(): array
    {
        [$params, $unsigned, $signed, $verified] = self::chain();
        return [
            'ChargeParams' => [$params],
            'UnsignedEntry' => [$unsigned],
            'SignedEntry' => [$signed],
            'VerifiedCharge' => [$verified],
            'SpendingPolicy' => [SpendingPolicy::denyAll()->allowAsset($params->assetContract, '1')],
        ];
    }

    /** @return array{ChargeParams, UnsignedEntry, SignedEntry, VerifiedCharge} */
    private static function chain(): array
    {
        $fixture = Fixtures::load('delegated_transfer');
        $params = Fixtures::params($fixture);
        $unsigned = Sorocharge::buildChargeEntry($params, 'delegated', $fixture['delegate_signers']);
        $signed = Sorocharge::signEntry(
            $unsigned,
            Fixtures::signer(0x44),
            'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7',
            Sorocharge::TESTNET_PASSPHRASE,
        );
        $verified = Sorocharge::verifyEntry($signed, $params, 1000, Sorocharge::TESTNET_PASSPHRASE);
        return [$params, $unsigned, $signed, $verified];
    }

    /**
     * The suite must cover every class the extension defines, so a new one
     * cannot be added without deciding how it is protected.
     */
    public function testCoversEveryNativeClass(): void
    {
        $defined = [];
        foreach ((new \ReflectionExtension('sorocharge'))->getClasses() as $class) {
            if (!$class->isSubclassOf(\Throwable::class)) {
                $defined[] = $class->getName();
            }
        }
        $covered = array_map(static fn (array $row): string => $row[0], array_values(self::nativeClasses()));
        self::assertEqualsCanonicalizing($defined, $covered);
    }

    /** @param class-string $class */
    #[DataProvider('extensionOnlyClasses')]
    public function testCannotBeConstructedWithNew(string $class): void
    {
        $this->assertRefused(static fn (): object => new $class());
    }

    /**
     * Final internal classes are what make PHP refuse to skip the
     * constructor; without `final`, newInstanceWithoutConstructor() would
     * return an object whose Rust value was never initialised.
     *
     * @param class-string $class
     */
    #[DataProvider('nativeClasses')]
    public function testCannotBeInstantiatedWithoutItsConstructor(string $class): void
    {
        $reflection = new \ReflectionClass($class);
        self::assertTrue($reflection->isFinal(), "$class must stay final");
        self::assertTrue($reflection->isInternal(), "$class must be defined by the extension");
        $this->assertRefused(static fn (): object => $reflection->newInstanceWithoutConstructor());
    }

    /** @param class-string $class */
    #[DataProvider('nativeClasses')]
    public function testCannotBeUnserialized(string $class): void
    {
        foreach ([
            sprintf('O:%d:"%s":0:{}', strlen($class), $class),
            sprintf('O:%d:"%s":1:{s:6:"amount";s:1:"1";}', strlen($class), $class),
        ] as $payload) {
            // Refusal must be an exception: a `false` return with a notice
            // is also not an object, but it is not what PHP does today, and
            // a change in how it is refused deserves a look.
            $this->assertRefused(static fn (): mixed => unserialize($payload));
        }
    }

    #[DataProvider('nativeInstances')]
    public function testCannotBeSerialized(object $object): void
    {
        $this->assertRefused(static fn (): string => serialize($object));
    }

    #[DataProvider('nativeInstances')]
    public function testCannotBeCloned(object $object): void
    {
        $this->assertRefused(static fn (): object => clone $object);
    }

    /**
     * The values a caller reads off ChargeParams are the ones core checks
     * against. A write that "succeeded" on the PHP side only would make the
     * two disagree.
     */
    public function testChargeParamsPropertiesAreReadOnly(): void
    {
        $params = Fixtures::params(Fixtures::load('legacy_transfer'));
        $this->assertReadOnly($params, [
            'assetContract' => 'CDLZFC3SYJYDZT7K67VZ75HPJVIEUVNIXF47ZG2FB2RMQQVU2HHGCYSC',
            'amount' => '1',
            'payer' => 'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7',
            'recipient' => 'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7',
            'validUntilLedger' => 1,
        ]);
    }

    /**
     * A facilitator records what VerifiedCharge says was checked. It must
     * not be possible to change that record after the fact.
     */
    public function testVerifiedChargePropertiesAreReadOnly(): void
    {
        [, , , $verified] = self::chain();
        $this->assertReadOnly($verified, [
            'payer' => 'GCQJVJPUPJTVTABP7FK7RXBNFIKKLSM5EO7JP6DECJ77SOBUKWSPB64N',
            'nonce' => 1,
            'signatureExpirationLedger' => 1,
            'credentialKind' => 'legacy',
            'delegates' => [],
        ]);
    }

    /** @param array<string, mixed> $writes property => value to attempt */
    private function assertReadOnly(object $object, array $writes): void
    {
        foreach ($writes as $property => $value) {
            $before = $object->$property;
            self::assertNotSame($value, $before, "pick a different value to write to $property");
            $refused = false;
            try {
                $object->$property = $value;
            } catch (\Throwable) {
                $refused = true;
            }
            self::assertTrue($refused, "writing $property was not refused");
            self::assertSame($before, $object->$property, "$property changed after a refused write");
            unset($object->$property);
            self::assertSame($before, $object->$property, "$property changed after unset()");
        }
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefused(\Closure $attempt): void
    {
        $refused = false;
        $result = null;
        try {
            $result = $attempt();
        } catch (\Throwable) {
            $refused = true;
        }
        self::assertTrue($refused, sprintf(
            'PHP obtained %s from a native class without the extension creating it',
            get_debug_type($result),
        ));
    }
}
