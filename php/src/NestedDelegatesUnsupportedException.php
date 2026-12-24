<?php

declare(strict_types=1);

namespace Sorocharge;

/** The entry uses nested CAP-71 delegate nodes, which sorocharge-core does not interpret or authorize. */
final class NestedDelegatesUnsupportedException extends SorochargeException
{
}
