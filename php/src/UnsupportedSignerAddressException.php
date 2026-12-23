<?php

declare(strict_types=1);

namespace Sorocharge;

/**
 * The signer's address is not an Ed25519 account (`G...`), so it has no
 * public key to sign with: for example a contract (`C...`) or muxed (`M...`)
 * address.
 */
final class UnsupportedSignerAddressException extends SorochargeException
{
}
