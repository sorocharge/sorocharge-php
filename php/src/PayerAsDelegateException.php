<?php

declare(strict_types=1);

namespace Sorocharge;

/** A delegated credential listed the payer as one of its own delegate signers, which CAP-71-01 forbids. */
final class PayerAsDelegateException extends SorochargeException
{
}
