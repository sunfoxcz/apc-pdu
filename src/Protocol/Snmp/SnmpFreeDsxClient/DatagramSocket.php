<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient;

use FreeDSx\Socket\Socket;

/** Preserve fractional seconds instead of truncating the caller's timeout. */
final class DatagramSocket extends Socket
{
    protected function setStreamOpts(): void
    {
        $micros = $this->options['timeout_micros'];
        stream_set_timeout($this->socket, intdiv($micros, 1_000_000), $micros % 1_000_000);
    }
}
