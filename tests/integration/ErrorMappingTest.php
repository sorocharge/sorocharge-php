<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sorocharge\ChargeParams;
use Sorocharge\SignedEntry;
use Sorocharge\Sorocharge;
use Sorocharge\SorochargeException;

/**
 * Every sorocharge-core error variant, triggered the way a caller would hit
 * it: through the public facade, against the compiled extension, with no
 * test hook.
 *
 * ExceptionHierarchyTest proves the variant-to-class table in src/errors.rs
 * by asking a test hook to raise each variant. That covers the table but not
 * the paths: it cannot notice a binding that catches a core error and
 * rethrows something else, or a field of the variant that never reaches the
 * caller. This test closes both gaps, and needs no test hooks, so it also
 * runs against the release binary.
 *
 * The PHP classes carry no typed properties: a variant's fields cross the
 * boundary in the message. So for every field a variant carries, its value is
 * asserted to appear in the message, using a value chosen by the test so a
 * coincidental match is unlikely.
 */
final class ErrorMappingTest extends TestCase
{
    private const NOT_A_STRKEY = 'GNOTANADDRESSXYZ';
    private const OTHER_CONTRACT = 'CDLZFC3SYJYDZT7K67VZ75HPJVIEUVNIXF47ZG2FB2RMQQVU2HHGCYSC';
    private const UNKNOWN_PASSPHRASE = 'Sorocharge Error Mapping Test Network ; 2026';

    /**
     * Variants with no public path that can raise them, and why. A variant
     * listed here must not also have a trigger below.
     */
    private const NOT_REACHABLE_FROM_PUBLIC_API = [
        // Raised only when the operating system's random-number source fails
        // while build_charge_entry draws a nonce. Its mapping is covered by
        // ExceptionHierarchyTest's test hook.
        'NonceGenerationFailed' => 'needs an OS entropy failure',
    ];

    /**
     * variant => [the closure that triggers it, the substrings the message
     * must contain: one per field the core variant carries].
     *
     * @return array<string, array{\Closure(): mixed, list<string>}>
     */
    private static function triggers(): array
    {
        $signed = Fixtures::load('legacy_transfer_signed');
        $passphrase = $signed['network_passphrase'];
        $signedEntry = static fn (): SignedEntry => SignedEntry::fromXdr($signed['signed_entry_xdr_base64']);
        $expected = static fn (array $overrides = []): ChargeParams => Fixtures::params(array_merge($signed, $overrides));
        $verify = static fn (ChargeParams $params, int $ledger = 1000, ?SignedEntry $entry = null): mixed
            => Sorocharge::verifyEntry($entry ?? $signedEntry(), $params, $ledger, $passphrase);

        $legacy = Fixtures::load('legacy_transfer');
        $delegated = Fixtures::load('delegated_transfer');
        $unsignedLegacy = static fn () => Sorocharge::buildChargeEntry(Fixtures::params($legacy), 'legacy');

        $effects = Fixtures::load('sac_native_transfer_events');
        $effectsExpected = static fn (string $payer): ChargeParams => new ChargeParams(
            $effects['asset_contract'],
            $effects['amount'],
            $payer,
            $effects['recipient'],
            1,
        );

        $expiry = $signed['valid_until_ledger'];
        $lateLedger = $expiry + 4242;
        $longExpiry = 1500;
        $allowance = 1123;

        return [
            'InvalidAddress' => [
                static fn () => new ChargeParams(
                    $legacy['asset_contract'],
                    '1',
                    self::NOT_A_STRKEY,
                    $legacy['recipient'],
                    1,
                ),
                [self::NOT_A_STRKEY],
            ],
            'UnsupportedCredentialType' => [
                static fn () => $verify($expected(), 1000, self::sourceAccountEntry($legacy)),
                [],
            ],
            'EmptyDelegateSigners' => [
                static fn () => Sorocharge::buildChargeEntry(Fixtures::params($delegated), 'delegated'),
                [],
            ],
            'DuplicateDelegateSigner' => [
                static fn () => Sorocharge::buildChargeEntry(
                    Fixtures::params($delegated),
                    'delegated',
                    [$delegated['delegate_signers'][0], $delegated['delegate_signers'][0]],
                ),
                [],
            ],
            'ExpiredEntry' => [
                static fn () => $verify($expected(), $lateLedger),
                [(string) $expiry, (string) $lateLedger],
            ],
            'ExpirationExceedsAllowance' => [
                static function () use ($legacy, $expected, $verify, $longExpiry, $allowance, $passphrase) {
                    $entry = Sorocharge::signEntry(
                        Sorocharge::buildChargeEntry($expected(['valid_until_ledger' => $longExpiry]), 'v2'),
                        Fixtures::signer(0x11),
                        $legacy['payer'],
                        $passphrase,
                    );
                    return $verify($expected(['valid_until_ledger' => $allowance]), 1000, $entry);
                },
                [(string) $longExpiry, (string) $allowance],
            ],
            'UnexpectedInvocationShape' => [
                static fn () => $verify($expected(), 1000, SignedEntry::fromXdr(base64_encode(str_replace(
                    'transfer',
                    'transfex',
                    base64_decode($signed['signed_entry_xdr_base64'], true),
                )))),
                [],
            ],
            'AssetMismatch' => [
                static fn () => $verify($expected(['asset_contract' => self::OTHER_CONTRACT])),
                [],
            ],
            'PayerMismatch' => [
                static fn () => $verify($expected(['payer' => $signed['recipient']])),
                [],
            ],
            'AmountMismatch' => [
                static fn () => $verify($expected(['amount' => '1000000001'])),
                [],
            ],
            'RecipientMismatch' => [
                static fn () => $verify($expected(['recipient' => $signed['payer']])),
                [],
            ],
            'InvalidSignature' => [
                static fn () => Sorocharge::verifyEntry(
                    $signedEntry(),
                    $expected(),
                    1000,
                    Sorocharge::PUBNET_PASSPHRASE,
                ),
                [],
            ],
            'NoMatchingCredentialNode' => [
                static fn () => Sorocharge::signEntry(
                    $unsignedLegacy(),
                    Fixtures::signer(0x22),
                    $legacy['recipient'],
                    $passphrase,
                ),
                [],
            ],
            'SimulationEventsMalformed' => [
                static fn () => Sorocharge::verifyTransferEffects(
                    [...$effects['diagnostic_events_xdr_base64'], 'not base64 xdr'],
                    $effectsExpected($effects['payer']),
                ),
                [],
            ],
            'UnexpectedBalanceChange' => [
                static fn () => Sorocharge::verifyTransferEffects(
                    $effects['diagnostic_events_xdr_base64'],
                    $effectsExpected($effects['recipient']),
                ),
                [],
            ],
            'ExpectedTransferMissing' => [
                static fn () => Sorocharge::verifyTransferEffects([], $effectsExpected($effects['payer'])),
                [],
            ],
            'SigningFailed' => [
                static fn () => Sorocharge::signEntry(
                    $unsignedLegacy(),
                    static fn (string $preimage): string => str_repeat("\0", 63),
                    $legacy['payer'],
                    $passphrase,
                ),
                [],
            ],
            'XdrEncodingFailed' => [
                static fn () => SignedEntry::fromXdr('not xdr'),
                [],
            ],
            'UnsupportedSignerAddress' => [
                static fn () => Sorocharge::signEntry(
                    $unsignedLegacy(),
                    Fixtures::signer(0x11),
                    $legacy['asset_contract'],
                    $passphrase,
                ),
                [$legacy['asset_contract']],
            ],
            'AmountNonPositive' => [
                static fn () => $verify($expected(['amount' => '0'])),
                [],
            ],
            'UnsupportedNetwork' => [
                static fn () => Sorocharge::caip2ForPassphrase(self::UNKNOWN_PASSPHRASE),
                [self::UNKNOWN_PASSPHRASE],
            ],
        ];
    }

    /** @return array<string, array{string}> */
    public static function reachableVariants(): array
    {
        $cases = [];
        foreach (array_keys(self::triggers()) as $variant) {
            $cases[$variant] = [$variant];
        }
        return $cases;
    }

    #[DataProvider('reachableVariants')]
    public function testVariantSurfacesAsExactlyItsOwnClassThroughThePublicApi(string $variant): void
    {
        [$trigger, $fields] = self::triggers()[$variant];
        $class = 'Sorocharge\\' . $variant . 'Exception';

        try {
            $trigger();
            self::fail("$variant: the trigger returned normally");
        } catch (SorochargeException $e) {
            // assertSame on the class name, not assertInstanceOf: a parent
            // class or the bare base class must fail this.
            self::assertSame($class, $e::class, "$variant surfaced as " . $e::class . ': ' . $e->getMessage());
            self::assertNotSame('', trim($e->getMessage()));
            self::assertNull($e->getPrevious());
            foreach ($fields as $field) {
                self::assertStringContainsString(
                    $field,
                    $e->getMessage(),
                    "$variant's message dropped the field value $field",
                );
            }
        }
    }

    /**
     * A new core variant must get a public-path trigger here, or a documented
     * reason it has none, as well as its row in ExceptionHierarchyTest.
     */
    public function testEveryCoreVariantIsTriggeredOrDocumentedAsUnreachable(): void
    {
        $reachable = array_keys(self::triggers());
        $unreachable = array_keys(self::NOT_REACHABLE_FROM_PUBLIC_API);

        self::assertSame([], array_values(array_intersect($reachable, $unreachable)));

        $covered = array_merge($reachable, $unreachable);
        $all = array_keys(ExceptionHierarchyTest::coreErrorVariants());
        sort($covered);
        sort($all);
        self::assertSame($all, $covered);
    }

    /**
     * The golden legacy entry with its address credentials replaced by
     * SOROBAN_CREDENTIALS_SOURCE_ACCOUNT, which carries no address to verify
     * against. Built by byte surgery on core's own vector rather than by
     * encoding XDR here: the leading 68 bytes of an unsigned legacy entry
     * are the credentials (discriminant 4, account ScAddress 40, nonce 8,
     * expiration ledger 4, and an empty ScVec signature 12: type, present
     * flag, length 0), and a source-account credential is the 4-byte
     * discriminant 0 alone.
     *
     * @param array<string, mixed> $legacy
     */
    private static function sourceAccountEntry(array $legacy): SignedEntry
    {
        $bytes = base64_decode($legacy['unsigned_entry_xdr_base64'], true);
        self::assertIsString($bytes);
        // SOROBAN_CREDENTIALS_ADDRESS, then SC_ADDRESS_TYPE_ACCOUNT.
        self::assertSame("\0\0\0\1\0\0\0\0", substr($bytes, 0, 8), 'fixture is not an address credential');
        // An empty SCV_VEC signature (type 16, present, length 0), then
        // SOROBAN_AUTHORIZED_FUNCTION_TYPE_CONTRACT_FN and SC_ADDRESS_TYPE_CONTRACT.
        self::assertSame(
            "\0\0\0\x10\0\0\0\1\0\0\0\0" . "\0\0\0\0\0\0\0\1",
            substr($bytes, 56, 20),
            'credentials are not 68 bytes long',
        );

        return SignedEntry::fromXdr(base64_encode("\0\0\0\0" . substr($bytes, 68)));
    }
}
