<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The examples that need no network or keys are run, so the README never
 * points at one that no longer works. They run in this process (no
 * subprocess), against the extension the suite already loaded.
 */
final class OfflineExamplesTest extends TestCase
{
    private static function runExample(string $example): string
    {
        ob_start();
        try {
            (static function (string $path): void {
                require $path;
            })(__DIR__ . '/../../examples/' . $example);
        } finally {
            $output = (string) ob_get_clean();
        }
        return $output;
    }

    public function testPayerGuardPaysTheFairChargeAndRefusesTheOthersBeforeSigning(): void
    {
        $output = self::runExample('x402-payer-guard.php');
        self::assertSame(1, substr_count($output, 'paid: payee verified'), $output);
        self::assertSame(2, substr_count($output, 'refused before signing'), $output);
    }

    public function testVerifyTransferEffectsExampleRuns(): void
    {
        self::assertNotSame('', self::runExample('verify-transfer-effects.php'));
    }
}
