<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The examples that need no network or keys are run, so the README never
 * points at one that no longer works.
 */
final class OfflineExamplesTest extends TestCase
{
    private static function runExample(string $example): string
    {
        $extension = getenv('SOROCHARGE_EXTENSION');
        if ($extension === false || $extension === '') {
            self::markTestSkipped('SOROCHARGE_EXTENSION is not set (scripts/test.sh sets it)');
        }
        $command = sprintf(
            '%s -d extension=%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($extension),
            escapeshellarg(__DIR__ . '/../../examples/' . $example),
        );
        exec($command, $output, $status);
        $text = implode("\n", $output);
        self::assertSame(0, $status, $text);
        return $text;
    }

    public function testPayerGuardPaysTheFairChargeAndRefusesTheOthersBeforeSigning(): void
    {
        $output = self::runExample('x402-payer-guard.php');
        self::assertSame(1, substr_count($output, 'paid: payee verified'));
        self::assertSame(2, substr_count($output, 'refused before signing'));
    }

    public function testVerifyTransferEffectsExampleRuns(): void
    {
        self::assertNotSame('', self::runExample('verify-transfer-effects.php'));
    }
}
