<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sorocharge\InvalidSignatureException;
use Sorocharge\NoMatchingCredentialNodeException;
use Sorocharge\SignedEntry;
use Sorocharge\SigningFailedException;
use Sorocharge\UnsupportedSignerAddressException;
use Sorocharge\Sorocharge;
use Sorocharge\UnsignedEntry;

/**
 * signEntry is where a PHP closure crosses the FFI boundary. Every happy-path
 * test here proves the signature by verifying it through verifyEntry.
 */
final class SignEntryTest extends TestCase
{
    private const PASSPHRASE = Sorocharge::TESTNET_PASSPHRASE;

    /** @param 'legacy'|'v2'|'delegated' $kind */
    private static function unsigned(string $fixtureName, string $kind): UnsignedEntry
    {
        $fixture = Fixtures::load($fixtureName);
        return Sorocharge::buildChargeEntry(Fixtures::params($fixture), $kind, $fixture->delegateSigners());
    }

    /** @return array<string, array{string, 'legacy'|'v2'|'delegated', int, string}> */
    public static function signableEntries(): array
    {
        $delegated = Fixtures::load('delegated_transfer');
        return [
            'legacy, payer key' => ['legacy_transfer', 'legacy', 0x11, Fixtures::load('legacy_transfer')->payer()],
            'v2, payer key' => ['address_v2_transfer', 'v2', 0x11, Fixtures::load('address_v2_transfer')->payer()],
            // The fixture lists delegates sorted by address: seed 0x55 first, 0x44 second.
            'delegated, first delegate' => ['delegated_transfer', 'delegated', 0x55, $delegated->delegateSigners()[0]],
            'delegated, second delegate' => ['delegated_transfer', 'delegated', 0x44, $delegated->delegateSigners()[1]],
        ];
    }

    /** @param 'legacy'|'v2'|'delegated' $kind */
    #[DataProvider('signableEntries')]
    public function testSignatureRoundTripsThroughVerifyEntry(string $fixtureName, string $kind, int $seed, string $address): void
    {
        $fixture = Fixtures::load($fixtureName);
        $preimages = [];
        $sign = Fixtures::signer($seed);

        $signed = Sorocharge::signEntry(
            self::unsigned($fixtureName, $kind),
            static function (string $preimage) use ($sign, &$preimages): string {
                $preimages[] = $preimage;
                return $sign($preimage);
            },
            $address,
            self::PASSPHRASE,
        );

        self::assertInstanceOf(SignedEntry::class, $signed);
        self::assertCount(1, $preimages, 'the signing closure must be called exactly once');
        self::assertSame(32, strlen($preimages[0]));

        Sorocharge::verifyEntry($signed, Fixtures::params($fixture), 1000, self::PASSPHRASE);

        // The serialized entry survives the wire and still verifies.
        Sorocharge::verifyEntry(SignedEntry::fromXdr($signed->toXdr()), Fixtures::params($fixture), 1000, self::PASSPHRASE);
    }

    public function testSignatureIsBoundToTheNetwork(): void
    {
        $fixture = Fixtures::load('legacy_transfer');
        $signed = Sorocharge::signEntry(self::unsigned('legacy_transfer', 'legacy'), Fixtures::signer(0x11), $fixture->payer(), self::PASSPHRASE);

        $this->expectException(InvalidSignatureException::class);
        Sorocharge::verifyEntry($signed, Fixtures::params($fixture), 1000, Sorocharge::PUBNET_PASSPHRASE);
    }

    public function testWrongKeyForTheAddressFailsVerification(): void
    {
        $fixture = Fixtures::load('legacy_transfer');
        // Signed by the recipient's key (0x22) but claiming the payer's address.
        $signed = Sorocharge::signEntry(self::unsigned('legacy_transfer', 'legacy'), Fixtures::signer(0x22), $fixture->payer(), self::PASSPHRASE);

        $this->expectException(InvalidSignatureException::class);
        Sorocharge::verifyEntry($signed, Fixtures::params($fixture), 1000, self::PASSPHRASE);
    }

    public function testClosureExceptionReachesTheCallerUnchanged(): void
    {
        $original = new \RuntimeException('KMS unavailable');
        try {
            Sorocharge::signEntry(
                self::unsigned('legacy_transfer', 'legacy'),
                static fn (string $p): string => throw $original,
                Fixtures::load('legacy_transfer')->payer(),
                self::PASSPHRASE,
            );
            self::fail('signEntry returned despite the closure throwing');
        } catch (\RuntimeException $e) {
            self::assertSame($original, $e);
        }
    }

    /** @return array<string, array{mixed}> */
    public static function badSignatures(): array
    {
        return [
            'too short' => [str_repeat("\0", 63)],
            'too long' => [str_repeat("\0", 65)],
            'empty' => [''],
            'not a string' => [64],
            'null' => [null],
        ];
    }

    #[DataProvider('badSignatures')]
    public function testRejectsClosureReturningSomethingOtherThan64Bytes(mixed $returned): void
    {
        $this->expectException(SigningFailedException::class);
        Sorocharge::signEntry(
            self::unsigned('legacy_transfer', 'legacy'),
            // @phpstan-ignore argument.type (a closure returning the wrong type, on purpose)
            static fn (string $p): mixed => $returned,
            Fixtures::load('legacy_transfer')->payer(),
            self::PASSPHRASE,
        );
    }

    public function testDelegateSignedWithAnotherDelegatesKeyFailsVerification(): void
    {
        $fixture = Fixtures::load('delegated_transfer');
        $signed = Sorocharge::signEntry(
            self::unsigned('delegated_transfer', 'delegated'),
            Fixtures::signer(0x44),
            $fixture->delegateSigners()[0],
            self::PASSPHRASE,
        );

        $this->expectException(InvalidSignatureException::class);
        Sorocharge::verifyEntry($signed, Fixtures::params($fixture), 1000, self::PASSPHRASE);
    }

    public function testRejectsAddressWithNoCredentialNode(): void
    {
        $this->expectException(NoMatchingCredentialNodeException::class);
        Sorocharge::signEntry(
            self::unsigned('legacy_transfer', 'legacy'),
            Fixtures::signer(0x22),
            Fixtures::load('legacy_transfer')->recipient(),
            self::PASSPHRASE,
        );
    }

    public function testRejectsContractAddressAsSigner(): void
    {
        // Core 0.2.0 reports this as its own variant; before, it was a
        // SigningFailed. Both extend SorochargeException.
        $this->expectException(UnsupportedSignerAddressException::class);
        Sorocharge::signEntry(
            self::unsigned('legacy_transfer', 'legacy'),
            Fixtures::signer(0x11),
            Fixtures::load('legacy_transfer')->assetContract(),
            self::PASSPHRASE,
        );
    }

    public function testRejectsEmptyNetworkPassphrase(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Sorocharge::signEntry(
            self::unsigned('legacy_transfer', 'legacy'),
            Fixtures::signer(0x11),
            Fixtures::load('legacy_transfer')->payer(),
            '',
        );
    }

    /**
     * A fatal error inside the closure is an engine bailout (a longjmp). It
     * must stop the script like any fatal error: not crash PHP, and not be
     * turned into a catchable exception. Run in a child process because the
     * fatal error ends it.
     */
    public function testFatalErrorInClosureStopsTheScriptCleanly(): void
    {
        $script = <<<'PHP'
            require getenv('SOROCHARGE_AUTOLOAD');
            $f = \Sorocharge\Tests\Fixtures::load('legacy_transfer');
            $entry = \Sorocharge\Sorocharge::buildChargeEntry(\Sorocharge\Tests\Fixtures::params($f), 'legacy');
            register_shutdown_function(static function (): void { echo "shutdown-ran\n"; });
            try {
                \Sorocharge\Sorocharge::signEntry($entry, static fn (string $p): string => str_repeat('x', 256 * 1024 * 1024), $f->payer(), 'Test SDF Network ; September 2015');
            } catch (\Throwable $e) {
                echo "caught\n";
            }
            echo "continued\n";
            PHP;

        $command = [
            PHP_BINARY,
            '-d', 'extension=' . self::extensionPath(),
            '-d', 'memory_limit=32M',
            '-r', $script,
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'SOROCHARGE_AUTOLOAD' => dirname(__DIR__, 2) . '/vendor/autoload.php',
        ]);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);

        // Not a specific code: PHP reports a fatal error as 255 on most
        // builds but as 1 on others (PHP 8.1 on macOS, for one), and which it
        // is says nothing about the behaviour under test. What matters is that
        // the script died, that it died of the memory limit, and -- the four
        // assertions below -- that the error was not catchable and execution
        // did not continue past it.
        self::assertNotSame(0, $exitCode, "expected a fatal-error exit, got success; stderr: $stderr");
        self::assertStringContainsString('Allowed memory size', $stdout . $stderr);
        self::assertStringNotContainsString('caught', $stdout);
        self::assertStringNotContainsString('continued', $stdout);

        // Whether PHP runs shutdown functions after the memory limit is
        // exhausted depends on the engine version: on 8.1 stdout comes back
        // empty, from 8.2 the handler runs. Measured on both Linux and macOS
        // across 8.1-8.5, so it tracks the version and not the platform.
        //
        // Either way it is PHP's own behaviour, not something this extension
        // can influence; the claim under test -- that a fatal error in the
        // callback stops the script exactly as it would anywhere else -- is
        // carried by the assertions above. This one adds that the process
        // shut down in an orderly way rather than crashing, where the engine
        // is able to show it.
        if (PHP_VERSION_ID >= 80200) {
            self::assertStringContainsString('shutdown-ran', $stdout);
        }
    }

    private static function extensionPath(): string
    {
        $path = getenv('SOROCHARGE_EXTENSION');
        self::assertIsString($path, 'SOROCHARGE_EXTENSION must point at the built extension');
        return $path;
    }
}
