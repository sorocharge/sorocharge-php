<?php

declare(strict_types=1);

namespace Sorocharge;

/**
 * The network passphrase is neither Stellar pubnet's nor testnet's, so it
 * has no CAIP-2 identifier.
 */
final class UnsupportedNetworkException extends SorochargeException
{
}
