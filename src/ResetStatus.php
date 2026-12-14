<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

enum ResetStatus
{
    case Consistent;
    case Changed;
    case Unavailable;
    case Unverified;
}
