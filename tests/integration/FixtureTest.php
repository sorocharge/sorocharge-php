<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The typed fixture reader the suite relies on: a wrong or missing field must
 * stop the test that reads it, never reach the extension as the wrong type.
 */
final class FixtureTest extends TestCase
{
    public function testReadsTypedValues(): void
    {
        $fixture = Fixtures::load('delegated_transfer');
        self::assertSame('delegated_transfer', $fixture->name);
        self::assertMatchesRegularExpression('/^[0-9]+$/', $fixture->amount());
        self::assertCount(2, $fixture->delegateSigners());
        self::assertSame([], Fixtures::load('legacy_transfer')->delegateSigners());
    }

    public function testMissingKeyFailsLoudly(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionMessage("legacy_transfer has no key 'network_passphrase'");
        Fixtures::load('legacy_transfer')->networkPassphrase();
    }

    public function testWrongTypeFailsLoudly(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage("'valid_until_ledger' should be a string, got int");
        Fixtures::load('legacy_transfer')->string('valid_until_ledger');
    }

    public function testOverrideReturnsACopy(): void
    {
        $original = Fixtures::load('legacy_transfer');
        $changed = $original->with('amount', '1');
        self::assertSame('1', $changed->amount());
        self::assertNotSame('1', $original->amount());
    }

    public function testOverridingAnAbsentKeyIsRefused(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        Fixtures::load('legacy_transfer')->with('ammount', '1');
    }
}
