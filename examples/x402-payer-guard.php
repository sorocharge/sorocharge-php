<?php

declare(strict_types=1);

/**
 * The payer's side of an x402 or MPP charge: what to check before you sign.
 *
 *   php -d extension=target/release/libsorocharge.so examples/x402-payer-guard.php
 *
 * Needs no network, keys or environment. It uses a throwaway key derived from
 * a fixed seed (the same never-funded test key as sorocharge-core's golden
 * vectors), and nothing is submitted.
 *
 * An AI agent or wallet backend that pays for API calls receives a payment
 * requirement from the server: an amount, an asset, a recipient, a network
 * and an expiry. A server it does not control chooses every one of those, so
 * the payer checks each against its own limits before the key is touched:
 *
 *   1. the network named on the wire is the one it signs for,
 *   2. the charge is within its SpendingPolicy,
 *   3. the expiry it is about to sign is the one it means to grant.
 *
 * Then it signs, and the payee runs verifyEntry against the same charge.
 */

namespace SorochargeExamples;

use Sorocharge\ChargeParams;
use Sorocharge\PolicyViolationException;
use Sorocharge\Sorocharge;
use Sorocharge\SpendingPolicy;
use Sorocharge\SorochargeException;

require __DIR__ . '/../vendor/autoload.php';

const ASSET = 'CAZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGGJH';
const PAYER = 'GDIEVMRSOQV3JKZ2CNUL2RQV4TTNAISKW4NAC25PQUQKGMWJO6DTOAE7';  // seed 0x11
const API_PROVIDER = 'GCQJVJPUPJTVTABP7FK7RXBNFIKKLSM5EO7JP6DECJ77SOBUKWSPB64N';
const UNKNOWN_PARTY = 'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7';

$passphrase = Sorocharge::TESTNET_PASSPHRASE;

// The agent's own rules: this one asset, at most 0.5 units (5,000,000 base
// units at 7 decimals) per call, and only to the provider it signed up with.
$policy = SpendingPolicy::denyAll()
    ->allowAsset(ASSET, '5000000')
    ->allowRecipient(API_PROVIDER);

// A throwaway signing key. In production this closure calls your KMS or HSM.
$secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x11", 32)));
$signPreimage = static fn (string $preimage): string => sodium_crypto_sign_detached($preimage, $secretKey);

/**
 * Three payment requirements, as a server might send them. Only the first is
 * one this agent should pay.
 *
 * @var array<string, array{network: string, amount: string, payTo: string}>
 */
$requirements = [
    'fair price, known provider' => ['network' => 'stellar:testnet', 'amount' => '2500000', 'payTo' => API_PROVIDER],
    'price inflated 100x' => ['network' => 'stellar:testnet', 'amount' => '250000000', 'payTo' => API_PROVIDER],
    'pay someone else' => ['network' => 'stellar:testnet', 'amount' => '2500000', 'payTo' => UNKNOWN_PARTY],
];

$currentLedger = 1_000_000;
$validUntil = $currentLedger + 60; // about five minutes of ledgers

foreach ($requirements as $label => $requirement) {
    echo "\n== $label\n";
    try {
        // 1. The wire names a CAIP-2 network; signing binds a passphrase.
        //    The same mapping core's x402 and MPP crates use links the two.
        if ($requirement['network'] !== Sorocharge::caip2ForPassphrase($passphrase)) {
            echo "refused: the server asked for {$requirement['network']}\n";
            continue;
        }

        $charge = new ChargeParams(ASSET, $requirement['amount'], PAYER, $requirement['payTo'], $validUntil);

        // 2. The server chose the amount and recipient; the agent's policy decides.
        $policy->check($charge);

        // 3. Build, and read back the expiry before signing it.
        $unsigned = Sorocharge::buildChargeEntry($charge, 'v2');
        printf("authorizing until ledger %d\n", $unsigned->signatureExpirationLedger());

        $signed = Sorocharge::signEntry($unsigned, $signPreimage, PAYER, $passphrase);

        // What the payee does with it: verify against the charge it asked for.
        $verified = Sorocharge::verifyEntry($signed, $charge, $currentLedger, $passphrase);
        printf("paid: payee verified nonce %d from %s\n", $verified->nonce, $verified->payer);
    } catch (PolicyViolationException $e) {
        echo "refused before signing: {$e->getMessage()}\n";
    } catch (SorochargeException $e) {
        echo 'failed: ' . $e::class . ": {$e->getMessage()}\n";
    }
}
