<?php

/**
 * Static-analysis stubs for the functions the extension exposes only when
 * built with the `test-hooks` feature (src/test_hooks.rs). Never loaded at
 * runtime, and never part of the shipped surface, which is why they are not
 * in php/stubs/sorocharge.stub.php. PHPStan reads this file so the suite can
 * be analysed; tests/integration/StubsTest.php fails if it and the loaded
 * test build disagree.
 */

namespace Sorocharge\Internal {
    /**
     * Panics in Rust on purpose. Throws
     * `Sorocharge\InternalErrorException`.
     */
    function trigger_panic(): void
    {
    }

    /**
     * Throws the exception mapped from the named `SorochargeError` variant,
     * or `\InvalidArgumentException` for a name that is not one.
     */
    function throw_core_error(string $variant): void
    {
    }
}
