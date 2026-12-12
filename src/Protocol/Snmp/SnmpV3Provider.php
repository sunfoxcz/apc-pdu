<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\PduException;

final class SnmpV3Provider extends AbstractSnmpProvider
{
    /** @var array{string, string, string, string, string, string} */
    private readonly array $credentials;

    public function __construct(
        SnmpClientInterface $client,
        string $username,
        string $authPassphrase,
        string $privPassphrase = '',
        string $authProtocol = 'SHA',
        string $privProtocol = 'AES',
        int $outletsPerPdu = 24,
    ) {
        parent::__construct($client, $outletsPerPdu);

        if ($privPassphrase !== '' && $authPassphrase === '') {
            throw new PduException('SNMPv3 privacy requires authentication');
        }

        $securityLevel = match (true) {
            $privPassphrase !== '' => 'authPriv',
            $authPassphrase !== '' => 'authNoPriv',
            default => 'noAuthNoPriv',
        };
        $this->credentials = [
            $username, $securityLevel, $authProtocol, $authPassphrase, $privProtocol, $privPassphrase,
        ];
    }

    protected function read(string $oid): string
    {
        return $this->client->getV3($oid, ...$this->credentials);
    }

    protected function readBatch(array $oids): array
    {
        return $this->client->getV3Batch($oids, ...$this->credentials);
    }

    protected function write(string $oid, string $type, string $value): void
    {
        $this->writableClient()->setV3($oid, $type, $value, ...$this->credentials);
    }
}
