<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient;

use FreeDSx\Socket\Exception\ConnectionException;
use FreeDSx\Socket\Exception\PartialMessageException;
use FreeDSx\Socket\Queue\Asn1MessageQueue;
use FreeDSx\Socket\Queue\Message;

final class DatagramQueue extends Asn1MessageQueue
{
    /** @param string $bytes */
    protected function decode($bytes): Message
    {
        try {
            return parent::decode($bytes);
        } catch (PartialMessageException $error) {
            // A UDP datagram cannot be completed by reading another UDP datagram.
            throw new ConnectionException('Incomplete SNMP response datagram.', 0, $error);
        }
    }
}
