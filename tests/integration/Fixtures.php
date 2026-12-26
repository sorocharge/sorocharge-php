<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use Sorocharge\ChargeParams;

/** Loads sorocharge-core's golden vectors from tests/fixtures/. */
final class Fixtures
{
    public static function load(string $name): Fixture
    {
        return Fixture::load($name);
    }

    public static function params(Fixture $fixture): ChargeParams
    {
        return $fixture->params();
    }

    /**
     * The ed25519 secret key behind a golden-vector address: core derives
     * every fixture key from a 32-byte seed of one repeated byte (payer 0x11,
     * recipient 0x22, delegates 0x44 and 0x55). Unfunded, test-only keys.
     *
     * @return non-empty-string
     */
    public static function secretKey(int $seedByte): string
    {
        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat(chr($seedByte), 32)));
    }

    /**
     * A signing closure in the shape signEntry expects, backed by a fixture key.
     *
     * @return \Closure(string): string
     */
    public static function signer(int $seedByte): \Closure
    {
        $secretKey = self::secretKey($seedByte);
        return static fn (string $preimage): string => sodium_crypto_sign_detached($preimage, $secretKey);
    }

    /** Strict base64 decoding of a fixture's XDR, failing loudly on bad input. */
    public static function decode(string $base64): string
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false) {
            throw new \UnexpectedValueException('not valid base64');
        }
        return $bytes;
    }
}
