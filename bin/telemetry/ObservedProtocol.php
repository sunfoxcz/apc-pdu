<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use FreeDSx\Snmp\Message\Request\MessageRequestInterface;
use FreeDSx\Snmp\Message\Response\MessageResponse;
use FreeDSx\Snmp\Message\Response\MessageResponseInterface;
use FreeDSx\Snmp\Protocol\ClientProtocolHandler;
use FreeDSx\Socket\Queue\Asn1MessageQueue;

/** Counts entries into the library's send path. Packet delivery requires separate observation. */
final class ObservedProtocol extends ClientProtocolHandler
{
    public int $dataSends = 0;
    public int $discoverySends = 0;

    protected function queue(): Asn1MessageQueue
    {
        return $this->queue ??= new DatagramQueue($this->socket(), $this->encoder(), MessageResponse::class);
    }

    protected function sendRequestGetResponse(MessageRequestInterface $message): ?MessageResponseInterface
    {
        if (count($message->getRequest()->getOids()) === 0) {
            $this->discoverySends++;
        } else {
            $this->dataSends++;
        }
        return parent::sendRequestGetResponse($message);
    }
}
