<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient;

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
    public bool $writing = false;
    public ?\Closure $beforeSend = null;

    protected function queue(): Asn1MessageQueue
    {
        return $this->queue ??= new DatagramQueue($this->socket(), $this->encoder(), MessageResponse::class);
    }

    protected function sendRequestGetResponse(MessageRequestInterface $message): ?MessageResponseInterface
    {
        $this->beforeSend?->__invoke();
        if ($this->writing && $this->dataSends > 0) {
            throw new \Sunfox\ApcPdu\WriteUnconfirmedException("Refusing to repeat SET after rediscovery.");
        }
        if (count($message->getRequest()->getOids()) === 0) {
            $this->discoverySends++;
        } else {
            $this->dataSends++;
        }
        return parent::sendRequestGetResponse($message);
    }
}
