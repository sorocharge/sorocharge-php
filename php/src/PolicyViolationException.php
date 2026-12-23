<?php

declare(strict_types=1);

namespace Sorocharge;

/**
 * A charge breaks the payer's SpendingPolicy: an asset it does not allow, an
 * amount over that asset's per-payment limit, or a recipient it does not
 * list. Thrown by SpendingPolicy::check before anything is signed.
 */
final class PolicyViolationException extends SorochargeException
{
}
