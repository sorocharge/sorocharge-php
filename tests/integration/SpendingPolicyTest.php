<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\TestCase;
use Sorocharge\ChargeParams;
use Sorocharge\InvalidAddressException;
use Sorocharge\PolicyViolationException;
use Sorocharge\SorochargeException;
use Sorocharge\SpendingPolicy;

final class SpendingPolicyTest extends TestCase
{
    private const ASSET = 'CAZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGMZTGGJH';
    private const OTHER_ASSET = 'CBIELTK6YBZJU5UP2WWQEUCYKLPU6AUNZ2BQ4WWFEIE3USCIHMXQDAMA';
    private const PAYER = 'GDIEVMRSOQV3JKZ2CNUL2RQV4TTNAISKW4NAC25PQUQKGMWJO6DTOAE7';
    private const PAYEE = 'GCQJVJPUPJTVTABP7FK7RXBNFIKKLSM5EO7JP6DECJ77SOBUKWSPB64N';
    private const OTHER_PAYEE = 'GDLVS6J3XQJ2FAM2QJ6HNLNW7OUKJGXOAB7UT4WQTEWZTOBFVUWERBG7';

    private static function charge(string $amount, string $asset = self::ASSET, string $to = self::PAYEE): ChargeParams
    {
        return new ChargeParams($asset, $amount, self::PAYER, $to, 1000);
    }

    public function testDenyAllRefusesEverything(): void
    {
        $this->expectException(PolicyViolationException::class);
        SpendingPolicy::denyAll()->check(self::charge('1'));
    }

    public function testPermissiveAllowsEverything(): void
    {
        SpendingPolicy::permissive()->check(self::charge('170141183460469231731687303715884105727'));
        $this->addToAssertionCount(1);
    }

    public function testAllowsAnAssetUpToItsLimitAndNoFurther(): void
    {
        $policy = SpendingPolicy::denyAll()->allowAsset(self::ASSET, '100');
        $policy->check(self::charge('100'));

        try {
            $policy->check(self::charge('101'));
            self::fail('101 passed a 100 limit');
        } catch (PolicyViolationException $e) {
            self::assertInstanceOf(SorochargeException::class, $e);
            self::assertStringContainsString('at most 100', $e->getMessage());
        }

        $this->expectException(PolicyViolationException::class);
        $policy->check(self::charge('1', asset: self::OTHER_ASSET));
    }

    /** Limits are i128 strings, so a limit above PHP_INT_MAX is exact. */
    public function testLimitsAboveTheIntRangeAreExact(): void
    {
        $policy = SpendingPolicy::denyAll()->allowAsset(self::ASSET, '9223372036854775808');
        $policy->check(self::charge('9223372036854775808'));

        $this->expectException(PolicyViolationException::class);
        $policy->check(self::charge('9223372036854775809'));
    }

    public function testListingARecipientRestrictsToListedRecipients(): void
    {
        $policy = SpendingPolicy::permissive()->allowRecipient(self::PAYEE);
        $policy->check(self::charge('5'));

        $this->expectException(PolicyViolationException::class);
        $policy->check(self::charge('5', to: self::OTHER_PAYEE));
    }

    /** Each allow* call returns a new policy; a shared one is never widened. */
    public function testPoliciesAreImmutable(): void
    {
        $base = SpendingPolicy::denyAll();
        $wider = $base->allowAsset(self::ASSET, '10');
        self::assertNotSame($base, $wider);
        $wider->check(self::charge('10'));

        $this->expectException(PolicyViolationException::class);
        $base->check(self::charge('10'));
    }

    public function testRejectsAZeroOrMalformedLimit(): void
    {
        foreach (['0', '-1', '1.5', ' 1', '01', ''] as $limit) {
            try {
                SpendingPolicy::denyAll()->allowAsset(self::ASSET, $limit);
                self::fail("limit '$limit' was accepted");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAcceptsAContractAsset(): void
    {
        $policy = SpendingPolicy::denyAll()->allowAsset(self::OTHER_ASSET, '5');
        $policy->check(self::charge('5', self::OTHER_ASSET));
        $this->addToAssertionCount(1);
    }

    public function testRefusesAnAccountAsTheAsset(): void
    {
        // The issuer's G... account pasted in place of the token's C...
        // contract: ChargeParams refuses it, and so must the policy, at the
        // point the mistake is made rather than at payment time.
        foreach ([self::PAYER, self::PAYEE] as $account) {
            try {
                SpendingPolicy::denyAll()->allowAsset($account, '10');
                self::fail("account $account was accepted as an asset");
            } catch (\InvalidArgumentException $e) {
                self::assertSame(\InvalidArgumentException::class, $e::class);
                self::assertSame('assetContract must be a contract address (C...)', $e->getMessage());
            }
        }
    }

    public function testRefusesTheSameAssetsAsChargeParams(): void
    {
        // The two entry points that take an asset agree on what one is.
        foreach ([self::ASSET, self::PAYER, 'not-an-address'] as $asset) {
            $fromParams = self::outcome(static fn () => self::charge('1', $asset));
            $fromPolicy = self::outcome(static fn () => SpendingPolicy::denyAll()->allowAsset($asset, '1'));
            self::assertSame($fromParams, $fromPolicy, "outcomes differ for asset $asset");
        }
    }

    /** @return string the class of what $call throws, or 'ok' */
    private static function outcome(callable $call): string
    {
        try {
            $call();
            return 'ok';
        } catch (\Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
    }

    public function testRejectsAMalformedAsset(): void
    {
        $this->expectException(InvalidAddressException::class);
        SpendingPolicy::denyAll()->allowAsset('not-an-address', '10');
    }

    public function testRejectsAnInvalidAddress(): void
    {
        $this->expectException(InvalidAddressException::class);
        SpendingPolicy::denyAll()->allowRecipient('not-an-address');
    }

    public function testCannotBeConstructedDirectly(): void
    {
        $this->expectException(\Throwable::class);
        new SpendingPolicy();
    }
}
