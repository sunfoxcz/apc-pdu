<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

enum Property: string
{
    case ModelNumber = 'modelNumber';
    case FirmwareRevision = 'firmwareRevision';
    case SerialNumber = 'serialNumber';
    case NmcSerialNumber = 'nmcSerialNumber';
    case MeteredOutletCount = 'meteredOutletCount';
    case SwitchedOutletCount = 'switchedOutletCount';

    public function isString(): bool
    {
        return $this !== self::MeteredOutletCount && $this !== self::SwitchedOutletCount;
    }
}
