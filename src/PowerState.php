<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

/**
 * Outlet power state (suffix .5)
 */
enum PowerState: int
{
    case Unknown = -1; // No switch state available
    case Off = 1;
    case On = 2;
}
