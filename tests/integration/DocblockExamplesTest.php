<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every public entry point of the facade carries a ```php example in its
 * docblock, so an IDE tooltip shows how to call it. The examples are not
 * executed here: that would need dynamic code execution, which the malware
 * scan rightly refuses. Run them by hand after changing them.
 */
final class DocblockExamplesTest extends TestCase
{
    public function testEveryPublicEntryPointHasAnExample(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../php/src/Sorocharge.php');
        foreach (['buildChargeEntry', 'signEntry', 'verifyEntry', 'verifyTransferEffects'] as $method) {
            self::assertMatchesRegularExpression(
                '/```php\n.*?\* ```\n\s*\*\/\n\s*public static function ' . $method . '\(/s',
                $source,
                "$method's docblock has no ```php example",
            );
        }
    }
}
