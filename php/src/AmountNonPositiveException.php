<?php

declare(strict_types=1);

namespace Sorocharge;

/**
 * The charge amount is zero or negative, which is never a valid SEP-41
 * transfer. Raised when building an entry, and when verifying against
 * expected parameters with such an amount.
 */
final class AmountNonPositiveException extends SorochargeException
{
}
