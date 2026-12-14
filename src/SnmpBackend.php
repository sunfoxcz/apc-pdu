<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

enum SnmpBackend
{
    case Auto;
    case FreeDsx;
    case Native;
}
