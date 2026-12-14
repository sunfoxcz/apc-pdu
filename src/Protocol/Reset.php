<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

enum Reset
{
    case PeakPower;
    case Energy;
    case OutletsPeakPower;
    case OutletsEnergy;
}
