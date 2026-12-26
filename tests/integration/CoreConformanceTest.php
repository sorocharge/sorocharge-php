<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sorocharge\ChargeParams;
use Sorocharge\InvalidSignatureException;
use Sorocharge\SignedEntry;
use Sorocharge\Sorocharge;
use Sorocharge\UnexpectedBalanceChangeException;

/**
 * Runs every signer-level golden vector sorocharge-core tests itself against
 * through this binding, so "the PHP package and the Rust engine agree" is a
 * checked claim. The fixtures are copied from the exact core commit Cargo.lock
 * builds, by scripts/sync_core_fixtures.py, and CI fails if they drift.
 *
 * The other suites test this binding's own behaviour; this one only asks
 * whether PHP callers get the reference SDK's bytes and core's verdicts.
 */
final class CoreConformanceTest extends TestCase
{
    /** A valid account that is party to none of the recorded events. */
    private const SOMEONE_ELSE = 'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7';

    /**
     * Every unsigned fixture, with the credential kind it was generated for.
     *
     * @return array<string, array{string, 'legacy'|'v2'|'delegated'}>
     */
    public static function unsignedFixtures(): array
    {
        return [
            'legacy' => ['legacy_transfer', 'legacy'],
            'legacy, 1 base unit' => ['legacy_transfer_min_amount', 'legacy'],
            'legacy, i128::MAX' => ['legacy_transfer_max_amount', 'legacy'],
            'AddressV2' => ['address_v2_transfer', 'v2'],
            'AddressV2, contract payer' => ['address_v2_contract_payer', 'v2'],
            'delegated, 2 signers' => ['delegated_transfer', 'delegated'],
            'delegated, 3 unsorted signers' => ['delegated_transfer_many_signers', 'delegated'],
        ];
    }

    /**
     * Every fixture signed by the reference SDK's own `authorizeEntry`.
     *
     * @return array<string, array{string, 'legacy'|'v2'|'delegated'}>
     */
    public static function signedFixtures(): array
    {
        return [
            'legacy' => ['legacy_transfer_signed', 'legacy'],
            'AddressV2' => ['address_v2_transfer_signed', 'v2'],
            'delegated' => ['delegated_transfer_signed', 'delegated'],
        ];
    }

    /**
     * Building from a fixture's inputs gives the reference SDK's bytes. The
     * nonce is random per build and cannot be chosen from PHP, so the test
     * requires that the two encodings are the same length and differ at most
     * in one 8-byte window that holds the fixture's nonce, big-endian.
     *
     * @param 'legacy'|'v2'|'delegated' $kind
     */
    #[DataProvider('unsignedFixtures')]
    public function testBuildMatchesTheReferenceSdkExceptTheNonce(string $name, string $kind): void
    {
        $fixture = Fixtures::load($name);
        $entry = Sorocharge::buildChargeEntry(
            Fixtures::params($fixture),
            $kind,
            $fixture->delegateSigners(),
        );

        $expected = self::decode($fixture->unsignedEntryXdr());
        $actual = self::decode($entry->toXdr());
        self::assertSame(strlen($expected), strlen($actual), 'encodings differ in length');

        $nonce = self::nonceBytes($fixture->nonce());
        $matched = false;
        for ($at = strpos($expected, $nonce); $at !== false; $at = strpos($expected, $nonce, $at + 1)) {
            if (substr_replace($actual, $nonce, $at, 8) === $expected) {
                $matched = true;
                break;
            }
        }
        self::assertTrue(
            $matched,
            "the PHP-built entry differs from the reference SDK's beyond the nonce\n"
            . 'expected ' . bin2hex($expected) . "\nactual   " . bin2hex($actual),
        );
        self::assertSame($fixture->validUntilLedger(), $entry->signatureExpirationLedger());
    }

    /**
     * An entry the reference SDK signed decodes, re-encodes byte for byte,
     * passes verifyEntry, and reports exactly the payer, nonce, expiry and
     * credential the fixture was generated with.
     */
    #[DataProvider('signedFixtures')]
    public function testReferenceSdkSignatureVerifies(string $name, string $kind): void
    {
        $fixture = Fixtures::load($name);
        $entry = SignedEntry::fromXdr($fixture->signedEntryXdr());
        self::assertSame($fixture->signedEntryXdr(), $entry->toXdr());
        self::assertSame($fixture->validUntilLedger(), $entry->signatureExpirationLedger());

        $verified = Sorocharge::verifyEntry(
            $entry,
            Fixtures::params($fixture),
            $fixture->validUntilLedger() - 1,
            $fixture->networkPassphrase(),
        );

        self::assertSame($fixture->payer(), $verified->payer);
        self::assertSame((int) $fixture->nonce(), $verified->nonce);
        self::assertSame($fixture->validUntilLedger(), $verified->signatureExpirationLedger);
        self::assertSame($kind, $verified->credentialKind);
        $delegates = $fixture->delegateSigners();
        sort($delegates);
        $reported = $verified->delegates;
        sort($reported);
        self::assertSame($delegates, $reported);
    }

    /** The same signature is worthless on the other network: the passphrase is bound in. */
    #[DataProvider('signedFixtures')]
    public function testReferenceSdkSignatureFailsOnTheOtherNetwork(string $name, string $kind): void
    {
        $fixture = Fixtures::load($name);
        self::assertNotSame('', $kind);
        $this->expectException(InvalidSignatureException::class);
        Sorocharge::verifyEntry(
            SignedEntry::fromXdr($fixture->signedEntryXdr()),
            Fixtures::params($fixture),
            $fixture->validUntilLedger() - 1,
            Sorocharge::PUBNET_PASSPHRASE,
        );
    }

    /**
     * Both delegates signed the reference fixture, so a 2-of-2 policy passes
     * and a threshold one higher than the signatures carry fails.
     */
    public function testReferenceDelegatedSignatureMeetsItsThreshold(): void
    {
        $fixture = Fixtures::load('delegated_transfer_signed');
        $entry = SignedEntry::fromXdr($fixture->signedEntryXdr());
        $params = Fixtures::params($fixture);
        $ledger = $fixture->validUntilLedger() - 1;
        $weights = array_fill_keys($fixture->delegateSigners(), 1);

        Sorocharge::verifyDelegatedThreshold($entry, $params, $ledger, $fixture->networkPassphrase(), $weights, 2);

        $this->expectException(InvalidSignatureException::class);
        Sorocharge::verifyDelegatedThreshold($entry, $params, $ledger, $fixture->networkPassphrase(), $weights, 3);
    }

    /** A real testnet SAC transfer's events describe exactly the expected charge. */
    public function testRecordedTransferEventsPass(): void
    {
        $fixture = Fixtures::load('sac_native_transfer_events');
        Sorocharge::verifyTransferEffects($fixture->diagnosticEvents(), self::effectsParams($fixture));
        $this->addToAssertionCount(1);
    }

    /**
     * Recorded testnet events where the asset's issuer is a party. The SAC
     * reports those as a `mint` (issuer pays) or a `burn` (issuer is paid),
     * not a `transfer` (CAP-67). Core accepts them as the expected payment,
     * and refuses them once the party that is not the issuer is changed.
     *
     * @return array<string, array{string, string}>
     */
    public static function issuerEventFixtures(): array
    {
        return [
            'mint, issuer pays' => ['sac_issuer_mint_events', 'recipient'],
            'burn, issuer is paid' => ['sac_issuer_burn_events', 'payer'],
        ];
    }

    #[DataProvider('issuerEventFixtures')]
    public function testRecordedIssuerEventsPassAsTheExpectedCharge(string $name, string $party): void
    {
        $fixture = Fixtures::load($name);
        self::assertTrue($fixture->has($party));
        Sorocharge::verifyTransferEffects($fixture->diagnosticEvents(), self::effectsParams($fixture));
        $this->addToAssertionCount(1);
    }

    #[DataProvider('issuerEventFixtures')]
    public function testRecordedIssuerEventsFailForAnotherParty(string $name, string $party): void
    {
        $fixture = Fixtures::load($name)->with($party, self::SOMEONE_ELSE);
        $this->expectException(UnexpectedBalanceChangeException::class);
        Sorocharge::verifyTransferEffects($fixture->diagnosticEvents(), self::effectsParams($fixture));
    }

    private static function effectsParams(Fixture $fixture): ChargeParams
    {
        // Event fixtures carry no expiry; verifyTransferEffects ignores it.
        return new ChargeParams(
            $fixture->assetContract(),
            $fixture->amount(),
            $fixture->payer(),
            $fixture->recipient(),
            $fixture->has('ledger') ? $fixture->int('ledger') : 1,
        );
    }

    private static function decode(string $base64): string
    {
        $bytes = base64_decode($base64, true);
        self::assertIsString($bytes);
        return $bytes;
    }

    /** A decimal i64 as its 8-byte big-endian two's-complement XDR encoding. */
    private static function nonceBytes(string $nonce): string
    {
        return pack('J', (int) $nonce);
    }
}
