<?php

declare(strict_types=1);

namespace Sorocharge;

/**
 * The operating system's random-number source failed while drawing the
 * entry's nonce. Nothing about the input is wrong, and a retry may succeed.
 * The entry is never built with a fallback nonce.
 */
final class NonceGenerationFailedException extends SorochargeException
{
}
