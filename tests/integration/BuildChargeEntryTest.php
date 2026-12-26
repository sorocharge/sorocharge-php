<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sorocharge\AmountNonPositiveException;
use Sorocharge\ChargeParams;
use Sorocharge\DuplicateDelegateSignerException;
use Sorocharge\EmptyDelegateSignersException;
use Sorocharge\InvalidAddressException;
use Sorocharge\Sorocharge;
use Sorocharge\UnsignedEntry;

final class BuildChargeEntryTest extends TestCase
{
    /** Byte range of the i64 nonce in every fixture's credential XDR. */
    private const NONCE_OFFSET = 44;
    private const NONCE_LENGTH = 8;

    /** @return array<string, array{'legacy'|'v2'|'delegated', string}> */
    public static function credentialKinds(): array
    {
        return [
            'legacy' => ['legacy', 'legacy_transfer'],
            'v2' => ['v2', 'address_v2_transfer'],
            'delegated' => ['delegated', 'delegated_transfer'],
        ];
    }

    /**
     * Builds each credential kind from a stellar-sdk golden vector's inputs and
     * byte-diffs the XDR against the SDK's own output. The nonce is random per
     * build, so the fixture's (42) is spliced in before comparing.
     */
    /** @param 'legacy'|'v2'|'delegated' $kind */
    #[DataProvider('credentialKinds')]
    public function testMatchesStellarSdkGoldenVector(string $kind, string $fixtureName): void
    {
        $fixture = Fixtures::load($fixtureName);
        $entry = Sorocharge::buildChargeEntry(
            Fixtures::params($fixture),
            $kind,
            $fixture->delegateSigners(),
        );

        self::assertInstanceOf(UnsignedEntry::class, $entry);
        $expected = Fixtures::decode($fixture->unsignedEntryXdr());
        $actual = Fixtures::decode($entry->toXdr());
        self::assertSame(strlen($expected), strlen($actual));

        $withFixtureNonce = substr_replace(
            $actual,
            substr($expected, self::NONCE_OFFSET, self::NONCE_LENGTH),
            self::NONCE_OFFSET,
            self::NONCE_LENGTH,
        );
        self::assertSame(bin2hex($expected), bin2hex($withFixtureNonce));
    }

    public function testEachBuildGetsAFreshNonce(): void
    {
        $params = Fixtures::params(Fixtures::load('legacy_transfer'));
        $nonce = static fn (UnsignedEntry $e): string =>
            substr(Fixtures::decode($e->toXdr()), self::NONCE_OFFSET, self::NONCE_LENGTH);

        self::assertNotSame(
            $nonce(Sorocharge::buildChargeEntry($params, 'legacy')),
            $nonce(Sorocharge::buildChargeEntry($params, 'legacy')),
        );
    }

    public function testRejectsUnknownCredentialKind(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // @phpstan-ignore argument.type (an unknown kind, on purpose, to prove it is refused)
        Sorocharge::buildChargeEntry(Fixtures::params(Fixtures::load('legacy_transfer')), 'v3');
    }

    /** @return array<string, array{'legacy'|'v2'}> */
    public static function nonDelegatedKinds(): array
    {
        return ['legacy' => ['legacy'], 'v2' => ['v2']];
    }

    /** @param 'legacy'|'v2' $kind */
    #[DataProvider('nonDelegatedKinds')]
    public function testRejectsDelegatesForNonDelegatedKind(string $kind): void
    {
        $fixture = Fixtures::load('delegated_transfer');
        $this->expectException(\InvalidArgumentException::class);
        Sorocharge::buildChargeEntry(Fixtures::params($fixture), $kind, $fixture->delegateSigners());
    }

    public function testDelegatedRequiresAtLeastOneDelegate(): void
    {
        $this->expectException(EmptyDelegateSignersException::class);
        Sorocharge::buildChargeEntry(Fixtures::params(Fixtures::load('delegated_transfer')), 'delegated');
    }

    public function testDelegatedRejectsDuplicateDelegate(): void
    {
        $fixture = Fixtures::load('delegated_transfer');
        $delegate = $fixture->delegateSigners()[0];
        $this->expectException(DuplicateDelegateSignerException::class);
        Sorocharge::buildChargeEntry(Fixtures::params($fixture), 'delegated', [$delegate, $delegate]);
    }

    public function testDelegatedRejectsInvalidDelegateAddress(): void
    {
        $this->expectException(InvalidAddressException::class);
        Sorocharge::buildChargeEntry(Fixtures::params(Fixtures::load('delegated_transfer')), 'delegated', ['GNOPE']);
    }

    public function testDelegatedRejectsNonStringDelegate(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // @phpstan-ignore argument.type (a non-string delegate, on purpose, to prove it is refused)
        Sorocharge::buildChargeEntry(Fixtures::params(Fixtures::load('delegated_transfer')), 'delegated', [42]);
    }

    public function testUnsignedEntryCannotBeConstructedFromPhp(): void
    {
        $this->expectException(\Throwable::class);
        new UnsignedEntry();
    }

    /** Core 0.2.0 refuses a zero charge when building, not only when verifying. */
    public function testRefusesAZeroAmount(): void
    {
        $fixture = Fixtures::load('legacy_transfer')->with('amount', '0');
        $this->expectException(AmountNonPositiveException::class);
        Sorocharge::buildChargeEntry(Fixtures::params($fixture), 'legacy');
    }

    /** @param 'legacy'|'v2'|'delegated' $kind */
    #[DataProvider('credentialKinds')]
    public function testReportsTheExpiryItWasBuiltWith(string $kind, string $fixtureName): void
    {
        $fixture = Fixtures::load($fixtureName);
        $entry = Sorocharge::buildChargeEntry(Fixtures::params($fixture), $kind, $fixture->delegateSigners());
        self::assertSame($fixture->validUntilLedger(), $entry->signatureExpirationLedger());
    }
}
