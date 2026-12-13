<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Closure;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV3Provider;

final class BaselineClient implements SnmpClientInterface
{
    /** @param Closure(Batch): array<string, string> $read */
    private function __construct(private readonly Closure $read, private readonly bool $native)
    {
    }

    /** @param Closure(Batch): array<string, string> $read */
    public static function sample(Closure $read, bool $native): void
    {
        $pdu = new ApcPdu(new SnmpV3Provider(new self($read, $native), 'benchmark', 'unused', 'unused'));
        $pdu->getDeviceStatus(1);
        for ($number = 1; $number <= Plan::OUTLETS; $number++) {
            $pdu->getOutlet($number, 1)->getStatus();
        }
    }

    public function getHost(): string
    {
        return '';
    }

    public function getV1(string $oid, string $community): string
    {
        throw new PduException('The benchmark only supports SNMPv3.');
    }

    public function getV1Batch(array $oids, string $community): array
    {
        throw new PduException('The benchmark only supports SNMPv3.');
    }

    public function getV3(
        string $oid,
        string $username,
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): string {
        return ($this->read)(new Batch([$oid]))[$oid];
    }

    public function getV3Batch(
        array $oids,
        string $username,
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): array {
        if (!$this->native) {
            return ($this->read)(new Batch(array_values($oids)));
        }
        $values = [];
        foreach ($oids as $oid) {
            $values += ($this->read)(new Batch([$oid]));
        }
        return $values;
    }
}
