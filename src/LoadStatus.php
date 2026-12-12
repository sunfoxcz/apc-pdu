<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

/**
 * Device load status (suffix .4)
 */
enum LoadStatus: int
{
    case Normal = 2;
    case LowLoad = 1;
    case NearOverload = 3;
    case Overload = 4;
    case NotSupported = 5;
}
