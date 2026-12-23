<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\TestCase;
use Sorocharge\Sorocharge;
use Sorocharge\UnsupportedNetworkException;

final class NetworkTest extends TestCase
{
    public function testMapsBothPassphrasesToTheirCaip2Ids(): void
    {
        self::assertSame('stellar:testnet', Sorocharge::caip2ForPassphrase(Sorocharge::TESTNET_PASSPHRASE));
        self::assertSame('stellar:pubnet', Sorocharge::caip2ForPassphrase(Sorocharge::PUBNET_PASSPHRASE));
    }

    /** A CAIP-2 id where a passphrase belongs is the mistake this catches. */
    public function testRefusesAnythingElseIncludingACaip2Id(): void
    {
        foreach (['stellar:testnet', '', 'Test SDF Network ; September 2015 '] as $input) {
            try {
                Sorocharge::caip2ForPassphrase($input);
                self::fail("'$input' was accepted");
            } catch (UnsupportedNetworkException $e) {
                self::assertStringContainsString($input, $e->getMessage());
            }
        }
    }

    public function testNetworkIdIsTheSha256OfThePassphrase(): void
    {
        foreach ([Sorocharge::TESTNET_PASSPHRASE, Sorocharge::PUBNET_PASSPHRASE] as $passphrase) {
            $id = Sorocharge::networkIdHash($passphrase);
            self::assertSame(32, strlen($id));
            self::assertSame(hash('sha256', $passphrase, true), $id);
        }
    }
}
