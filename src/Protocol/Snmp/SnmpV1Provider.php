<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

final class SnmpV1Provider extends AbstractSnmpProvider
{
    public function __construct(
        SnmpClientInterface $client,
        private string $community = 'public',
        int $outletsPerPdu = 24,
    ) {
        parent::__construct($client, $outletsPerPdu);
    }

    protected function read(string $oid): string
    {
        return $this->client->getV1($oid, $this->community);
    }

    protected function readBatch(array $oids): array
    {
        return $this->client->getV1Batch($oids, $this->community);
    }

    protected function write(string $oid, string $type, string $value): void
    {
        $this->writableClient()->setV1($oid, $type, $value, $this->community);
    }
}
