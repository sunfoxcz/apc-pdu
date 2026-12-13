<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

class NoSnmpClientAvailableException extends PduException
{
    public function __construct()
    {
        parent::__construct(
            'No SNMP client available. Install freedsx/snmp 0.5.3 or later via Composer or enable ext-snmp.'
        );
    }
}
