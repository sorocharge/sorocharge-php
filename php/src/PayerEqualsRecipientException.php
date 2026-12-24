<?php

declare(strict_types=1);

namespace Sorocharge;

/** The charge names the same address as payer and recipient, which moves no value and is refused. */
final class PayerEqualsRecipientException extends SorochargeException
{
}
