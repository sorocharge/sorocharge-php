<?php

declare(strict_types=1);

namespace Sorocharge;

/** An entry from the wire lists its delegate signers out of ascending XDR address order, which CAP-71-01 forbids. */
final class UnsortedDelegateSignersException extends SorochargeException
{
}
