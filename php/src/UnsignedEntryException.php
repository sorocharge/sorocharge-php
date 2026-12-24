<?php

declare(strict_types=1);

namespace Sorocharge;

/** An entry from the wire carries no signature on any node: every signable node still holds the unsigned placeholder. */
final class UnsignedEntryException extends SorochargeException
{
}
