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
 * Native objects refuse properties the extension does not define. Without
 * that, `$verified->amount = '100'` "works" on a VerifiedCharge, which has no
 * amount and never checked one, and reads back as if it had; and
 * json_encode() of a ChargeParams carries whatever was attached to it.
 */
final class NoDynamicPropertiesTest extends TestCase
{
    /** @return array<string, array{object}> */
    public static function nativeInstances(): array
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

        return [
            'ChargeParams' => [$params],
            'UnsignedEntry' => [$unsigned],
            'SignedEntry' => [$signed],
            'VerifiedCharge' => [$verified],
            'SpendingPolicy' => [SpendingPolicy::denyAll()],
        ];
    }

    #[DataProvider('nativeInstances')]
    public function testRefusesADynamicProperty(object $object): void
    {
        try {
            $object->recipientMemo = 'unchecked';
            self::fail(sprintf('%s accepted a dynamic property', $object::class));
        } catch (\Error $e) {
            self::assertStringContainsString('Cannot create dynamic property', $e->getMessage());
        }
        self::assertArrayNotHasKey('recipientMemo', get_object_vars($object));
    }

    /** Defined properties still read as before. */
    public function testDefinedPropertiesStillRead(): void
    {
        $fixture = Fixtures::load('legacy_transfer');
        $params = Fixtures::params($fixture);
        self::assertSame($fixture['amount'], $params->amount);
        self::assertTrue(isset($params->amount));
        self::assertFalse(isset($params->note));
        self::assertSame(
            ['assetContract', 'amount', 'payer', 'recipient', 'validUntilLedger'],
            array_keys(json_decode((string) json_encode($params), true)),
        );
    }

    /** A class listed above but not defined would make the provider lie. */
    public function testCoversEveryNativeClass(): void
    {
        $defined = [];
        foreach ((new \ReflectionExtension('sorocharge'))->getClasses() as $class) {
            if (!$class->isSubclassOf(\Throwable::class)) {
                $defined[] = $class->getName();
            }
        }
        self::assertEqualsCanonicalizing(
            [ChargeParams::class, UnsignedEntry::class, SignedEntry::class, VerifiedCharge::class, SpendingPolicy::class],
            $defined,
        );
    }
}
