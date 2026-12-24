<?php

declare(strict_types=1);

namespace Sorocharge;

/**
 * Build, sign, and verify Soroban authorization entries for a single SEP-41
 * charge, backed by the native `sorocharge` extension.
 *
 * Every byte of XDR and every signature check comes from sorocharge-core
 * (Rust); this class only gives the native functions a typed, documented
 * entry point. There is no state: every call takes all it needs.
 */
final class Sorocharge
{
    /** Network passphrase for Stellar testnet. */
    public const TESTNET_PASSPHRASE = 'Test SDF Network ; September 2015';

    /** Network passphrase for Stellar mainnet (pubnet). */
    public const PUBNET_PASSPHRASE = 'Public Global Stellar Network ; September 2015';

    private function __construct()
    {
    }

    /**
     * Builds an unsigned authorization entry for `$params`.
     *
     * @param 'legacy'|'v2'|'delegated' $credentialKind Credential shape: legacy
     *     `Address`, CAP-71 `AddressV2` (mandatory from protocol 28), or CAP-71
     *     delegated signers.
     * @param list<string> $delegates Delegate signer addresses. Required and
     *     non-empty for `'delegated'`; must be empty otherwise.
     *
     * @throws \InvalidArgumentException for an unknown credential kind, or
     *     delegates passed with a kind that doesn't use them.
     * @throws EmptyDelegateSignersException for `'delegated'` with no delegates.
     * @throws DuplicateDelegateSignerException if a delegate is listed twice.
     * @throws InvalidAddressException for a delegate that isn't a valid strkey.
     * @throws SorochargeException for any other failure in sorocharge-core.
     *
     * Example: a payer authorizes 0.5 XLM, valid for about five minutes of
     * ledgers. Amounts are base-unit strings, never ints.
     *
     * ```php
     * $charge = new ChargeParams(
     *     assetContract: 'CAZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGGJH',
     *     amount: '5000000', // 0.5 XLM in stroops
     *     payer: 'GDIEVMRSOQV3JKZ2CNUL2RQV4TTNAISKW4NAC25PQUQKGMWJO6DTOAE7',
     *     recipient: 'GCQJVJPUPJTVTABP7FK7RXBNFIKKLSM5EO7JP6DECJ77SOBUKWSPB64N',
     *     validUntilLedger: $currentLedger + 60,
     * );
     *
     * // AddressV2 credentials are mandatory from protocol 28.
     * $unsigned = Sorocharge::buildChargeEntry($charge, 'v2');
     *
     * // A delegated entry names its delegate signers; other kinds take none.
     * $delegated = Sorocharge::buildChargeEntry($charge, 'delegated', [
     *     'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7',
     * ]);
     * ```
     */
    public static function buildChargeEntry(
        ChargeParams $params,
        string $credentialKind,
        array $delegates = [],
    ): UnsignedEntry {
        return Native\build_charge_entry($params, $credentialKind, $delegates);
    }

    /**
     * Signs `$entry` with a signature produced by `$signPreimage`.
     *
     * The private key never passes through this library: `$signPreimage` is
     * called once with the raw 32-byte signing preimage (a binary string) and
     * must return the raw 64-byte ed25519 signature over it, from wherever
     * the key lives (KMS, HSM, env var). An exception it throws reaches the
     * caller unchanged.
     *
     * @param callable(string): string $signPreimage
     * @param string $publicAddress The signer's `G...` address: the payer, or
     *     for a delegated entry, one of its delegates.
     * @param string $networkPassphrase The passphrase of the network the
     *     entry will be submitted to (see the *_PASSPHRASE constants). It is
     *     hashed into what gets signed, so a signature for one network is
     *     rejected on any other.
     *
     * @throws NoMatchingCredentialNodeException if `$publicAddress` is neither
     *     the entry's payer nor one of its delegates.
     * @throws SigningFailedException if `$signPreimage` returns anything but a
     *     64-byte string.
     * @throws UnsupportedSignerAddressException if `$publicAddress` is not an
     *     Ed25519 account (`G...`), e.g. a contract or muxed address.
     * @throws InvalidAddressException if `$publicAddress` is not a valid strkey.
     * @throws \InvalidArgumentException for an empty network passphrase.
     *
     * Example: sign with ext-sodium, the key loaded from wherever you keep
     * it. Only the closure ever touches it. `$unsigned` is the entry from
     * buildChargeEntry.
     *
     * ```php
     * $secretKey = loadPayerSecretKey(); // your code: 64-byte ed25519 secret key
     * $signed = Sorocharge::signEntry(
     *     $unsigned,
     *     fn (string $preimage): string => sodium_crypto_sign_detached($preimage, $secretKey),
     *     'GDIEVMRSOQV3JKZ2CNUL2RQV4TTNAISKW4NAC25PQUQKGMWJO6DTOAE7', // the payer
     *     Sorocharge::TESTNET_PASSPHRASE,
     * );
     * $wire = $signed->toXdr(); // base64 XDR for your x402/MPP payload
     * ```
     */
    public static function signEntry(
        UnsignedEntry $entry,
        callable $signPreimage,
        string $publicAddress,
        string $networkPassphrase,
    ): SignedEntry {
        return Native\sign_entry($entry, $signPreimage, $publicAddress, $networkPassphrase);
    }

    /**
     * Checks that `$entry` authorizes exactly the charge in `$expected`, and
     * returns what it checked only if it does. Throws for the first failing
     * check, in sorocharge-core's order:
     *
     * 0. AmountNonPositiveException: `$expected->amount` is zero, which is
     *    never a valid charge. Checked before the entry is read.
     * 1. ExpiredEntryException: the entry's expiry ledger is at or before
     *    `$currentLedger`.
     * 2. ExpirationExceedsAllowanceException: the entry stays valid past
     *    `$expected->validUntilLedger`, i.e. longer than you agreed to accept.
     *    Set it to the latest expiry you will honor, not the current ledger.
     * 3. UnexpectedInvocationShapeException: not a single SEP-41 transfer.
     * 4. AssetMismatchException
     * 5. PayerMismatchException: the authorizing address is not the payer.
     * 6. AmountMismatchException
     * 7. RecipientMismatchException
     * 8. InvalidSignatureException: no attached signature verifies for
     *    `$networkPassphrase`.
     *
     * For a delegated entry this proves at least one delegate signature is
     * genuine; the account contract's own signing policy is checked on-chain.
     * To check a weighted threshold of delegates off-chain as well, follow
     * this with verifyDelegatedThreshold.
     *
     * The returned VerifiedCharge carries the nonce and expiry that were
     * checked. Record the (payer, nonce) pair: verification alone does not
     * stop the same entry being presented twice.
     *
     * @throws SorochargeException (one of the subclasses above), or
     *     UnsupportedCredentialTypeException for a source-account credential.
     * @throws \InvalidArgumentException for a negative or out-of-range
     *     `$currentLedger`, or an empty network passphrase.
     *
     * Example: the payee decodes what arrived and checks it against the
     * charge it asked for. `validUntilLedger` is the latest expiry it will
     * accept.
     *
     * ```php
     * $expected = new ChargeParams(
     *     'CAZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGGJH',
     *     '5000000',
     *     'GDIEVMRSOQV3JKZ2CNUL2RQV4TTNAISKW4NAC25PQUQKGMWJO6DTOAE7',
     *     'GCQJVJPUPJTVTABP7FK7RXBNFIKKLSM5EO7JP6DECJ77SOBUKWSPB64N',
     *     $currentLedger + 60,
     * );
     * try {
     *     $verified = Sorocharge::verifyEntry(
     *         SignedEntry::fromXdr($wire),
     *         $expected,
     *         $currentLedger,
     *         Sorocharge::TESTNET_PASSPHRASE,
     *     );
     *     // Refuse a (payer, nonce) pair you have already accepted.
     *     $replayKey = $verified->payer . ':' . $verified->nonce;
     * } catch (AmountMismatchException $e) {
     *     // Presented for a different amount than you asked for.
     * } catch (SorochargeException $e) {
     *     // Any other failed check: do not serve the request.
     * }
     * ```
     */
    public static function verifyEntry(
        SignedEntry $entry,
        ChargeParams $expected,
        int $currentLedger,
        string $networkPassphrase,
    ): VerifiedCharge {
        return Native\verify_entry($entry, $expected, $currentLedger, $networkPassphrase);
    }

    /**
     * Checks that the delegate signatures on `$entry` that verify carry at
     * least `$threshold` total weight, the way a multisig account contract's
     * policy would, before you spend fees submitting it.
     *
     * This is an addition to verifyEntry, never a replacement: it checks the
     * expiry and the signatures, but not the asset, amount, payer or
     * recipient. Call verifyEntry first. Each delegate's weight counts once,
     * even if a crafted entry lists it twice, and a signature from an address
     * not in `$signerWeights` counts for nothing.
     *
     * @param array<string, int> $signerWeights Each delegate's `G...` address
     *     mapped to its weight (0 to 4294967295; the weights together must
     *     not exceed 4294967295).
     * @param int $threshold The weight required, 1 or more.
     *
     * @throws ExpiredEntryException
     * @throws ExpirationExceedsAllowanceException
     * @throws InvalidSignatureException if the valid signatures weigh less
     *     than `$threshold`.
     * @throws InvalidAddressException for a key that is not a valid strkey.
     * @throws \InvalidArgumentException for an empty or malformed weight
     *     table, a threshold below 1, or an out-of-range ledger.
     */
    public static function verifyDelegatedThreshold(
        SignedEntry $entry,
        ChargeParams $expected,
        int $currentLedger,
        string $networkPassphrase,
        array $signerWeights,
        int $threshold,
    ): void {
        Native\verify_delegated_threshold(
            $entry,
            $expected,
            $currentLedger,
            $networkPassphrase,
            $signerWeights,
            $threshold,
        );
    }

    /**
     * The CAIP-2 id x402 and MPP use for the network with this passphrase:
     * `stellar:testnet` or `stellar:pubnet`. Use it to match a 402
     * challenge's `network` field against the network you sign for.
     *
     * @throws UnsupportedNetworkException for any other passphrase, including
     *     a CAIP-2 id passed where a passphrase belongs.
     */
    public static function caip2ForPassphrase(string $networkPassphrase): string
    {
        return Native\caip2_for_passphrase($networkPassphrase);
    }

    /**
     * Stellar's `network_id` for this passphrase: its raw 32-byte SHA-256, as
     * a binary string. This is the value every signature is bound to.
     */
    public static function networkIdHash(string $networkPassphrase): string
    {
        return Native\network_id_hash($networkPassphrase);
    }

    /**
     * Checks that a simulation's events describe exactly one balance change:
     * the transfer in `$expected`, and nothing else.
     *
     * `verifyEntry` proves the payer authorized a charge. It cannot prove
     * that submitting the transaction moves only that charge — the same
     * invocation may emit a second transfer, a mint, a burn, or a clawback,
     * and a contract in the call tree is free to do so. Run this against the
     * events from `simulateTransaction` before you submit, and especially
     * before you sponsor the fees.
     *
     * Only the asset, payer, recipient, and amount of `$expected` are read;
     * `validUntilLedger` is ignored, because an event stream carries no
     * expiry. Pass the same `ChargeParams` you verified the entry against.
     *
     * An empty `$events` list throws: no events means the expected transfer
     * is absent, which is a failure and not a pass.
     *
     * @param list<string> $events Base64 `DiagnosticEvent` XDR, as returned
     *     in Soroban RPC's `diagnosticEventsXdr`. Non-contract events are
     *     ignored, so the full list can be passed through unfiltered.
     *
     * @throws SimulationEventsMalformedException if an event does not decode,
     *     or a balance event lacks the expected topics or data.
     * @throws UnexpectedBalanceChangeException for any extra or out-of-place
     *     balance movement, including a balance event from another contract.
     * @throws ExpectedTransferMissingException if the expected transfer is
     *     not among the events.
     * @throws \InvalidArgumentException if `$events` holds a non-string.
     *
     * Example: after verifyEntry passes, simulate the transaction that
     * carries the entry with your own RPC client, and check its events
     * against the same ChargeParams before submitting.
     *
     * ```php
     * // From Soroban RPC's simulateTransaction response.
     * $events = $simulation['diagnosticEventsXdr'] ?? [];
     * try {
     *     Sorocharge::verifyTransferEffects($events, $expected);
     *     // Exactly the expected transfer and nothing else: safe to submit.
     * } catch (UnexpectedBalanceChangeException $e) {
     *     // The transaction would also move funds you did not agree to.
     * } catch (SorochargeException $e) {
     *     // Malformed events, or the expected transfer is missing.
     * }
     * ```
     */
    public static function verifyTransferEffects(array $events, ChargeParams $expected): void
    {
        Native\verify_transfer_effects($events, $expected);
    }
}
