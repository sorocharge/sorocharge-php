<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Sorocharge\ChargeParams;
use Sorocharge\ExpiredEntryException;
use Sorocharge\InvalidAddressException;
use Sorocharge\InvalidSignatureException;
use Sorocharge\SignedEntry;
use Sorocharge\Sorocharge;

final class VerifyDelegatedThresholdTest extends TestCase
{
    private const PASSPHRASE = Sorocharge::TESTNET_PASSPHRASE;
    /** Delegate addresses of the delegated_transfer fixture and their key seeds. */
    private const DELEGATE_A = 'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7'; // seed 0x44
    private const DELEGATE_B = 'GDDIEJRXY7JRB3CXMJ56AC5CLHJFG5E7JKXWIRDQZ756KORV64ZEEQ3N'; // seed 0x55

    private static function params(): ChargeParams
    {
        return Fixtures::params(Fixtures::load('delegated_transfer'));
    }

    /** A delegated entry signed by delegate A only, from PHP. */
    private static function signedByA(): SignedEntry
    {
        $unsigned = Sorocharge::buildChargeEntry(self::params(), 'delegated', [self::DELEGATE_A, self::DELEGATE_B]);
        return Sorocharge::signEntry($unsigned, Fixtures::signer(0x44), self::DELEGATE_A, self::PASSPHRASE);
    }

    private static function check(SignedEntry $entry, array $weights, int $threshold, int $ledger = 100): void
    {
        Sorocharge::verifyDelegatedThreshold($entry, self::params(), $ledger, self::PASSPHRASE, $weights, $threshold);
    }

    public function testOneSignatureMeetsAThresholdItsWeightCovers(): void
    {
        self::check(self::signedByA(), [self::DELEGATE_A => 2, self::DELEGATE_B => 1], 2);
        $this->addToAssertionCount(1);
    }

    public function testOneSignatureCannotMeetATwoOfTwoPolicy(): void
    {
        $this->expectException(InvalidSignatureException::class);
        self::check(self::signedByA(), [self::DELEGATE_A => 1, self::DELEGATE_B => 1], 2);
    }

    public function testAnUnlistedSignerCountsForNothing(): void
    {
        $this->expectException(InvalidSignatureException::class);
        self::check(self::signedByA(), [self::DELEGATE_B => 5], 1);
    }

    public function testSignaturesForAnotherNetworkCountForNothing(): void
    {
        $this->expectException(InvalidSignatureException::class);
        Sorocharge::verifyDelegatedThreshold(
            self::signedByA(),
            self::params(),
            100,
            Sorocharge::PUBNET_PASSPHRASE,
            [self::DELEGATE_A => 1],
            1,
        );
    }

    public function testExpiryIsCheckedFirst(): void
    {
        $this->expectException(ExpiredEntryException::class);
        self::check(self::signedByA(), [self::DELEGATE_A => 1], 1, ledger: 123456);
    }

    /** It is a threshold check only: verifyEntry is what checks the charge. */
    public function testItDoesNotCheckTheChargeItself(): void
    {
        $other = new ChargeParams(
            'CAZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGGJH',
            '1',
            'GDIEVMRSOQV3JKZ2CNUL2RQV4TTNAISKW4NAC25PQUQKGMWJO6DTOAE7',
            'GCQJVJPUPJTVTABP7FK7RXBNFIKKLSM5EO7JP6DECJ77SOBUKWSPB64N',
            123456,
        );
        Sorocharge::verifyDelegatedThreshold(self::signedByA(), $other, 100, self::PASSPHRASE, [self::DELEGATE_A => 1], 1);
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{array<mixed>, int}> */
    public static function badArguments(): array
    {
        return [
            'empty weight table' => [[], 1],
            'a list, not a map' => [[1, 1], 1],
            'negative weight' => [[self::DELEGATE_A => -1], 1],
            'weight over u32' => [[self::DELEGATE_A => 4294967296], 1],
            'string weight' => [[self::DELEGATE_A => '1'], 1],
            'weights summing past u32' => [[self::DELEGATE_A => 4294967295, self::DELEGATE_B => 1], 1],
            'zero threshold' => [[self::DELEGATE_A => 1], 0],
            'threshold over u32' => [[self::DELEGATE_A => 1], 4294967296],
        ];
    }

    #[DataProvider('badArguments')]
    public function testRejectsMalformedArgumentsBeforeCoreSeesThem(array $weights, int $threshold): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::check(self::signedByA(), $weights, $threshold);
    }

    public function testRejectsAWeightKeyThatIsNotAnAddress(): void
    {
        $this->expectException(InvalidAddressException::class);
        self::check(self::signedByA(), ['not-an-address' => 1], 1);
    }

    #[DataProviderExternal(ChargeParamsTest::class, 'nonPaymentAddresses')]
    public function testRejectsAWeightKeyThatIsNotAPaymentAddress(string $address): void
    {
        $this->expectException(InvalidAddressException::class);
        $this->expectExceptionMessage($address);
        self::check(self::signedByA(), [$address => 1], 1);
    }
}
