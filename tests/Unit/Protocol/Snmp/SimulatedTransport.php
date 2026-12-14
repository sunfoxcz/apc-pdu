<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use Closure;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;
use Sunfox\ApcPdu\Protocol\Snmp\Transport;

final class SimulatedTransport implements Transport
{
    public const BASE = '.1.3.6.1.4.1.318.1.1.26.';
    public array $calls = [];
    public array $writes = [];
    public array $overrides = [];
    public ?Closure $respond = null;
    public ?PduException $failure = null;

    public function pdu(int $bulkRows = 0, int $index = 1, int $retries = 0): ApcPdu
    {
        $options = new ReadOptions(1000, $retries, $bulkRows);
        $provider = new SnmpProvider('test.invalid', $this, $options);
        return ApcPduClient::fromProvider($provider)->pdu($index);
    }

    public function lastRequests(): array
    {
        return [1, (int) (count($this->calls) === 1)];
    }

    public function get(
        array $oids,
        array $roots,
        int $rows,
        int $maxOids,
        ?\Closure $beforeSend = null,
    ): array {
        $this->calls[] = compact('oids', 'roots', 'rows', 'maxOids');
        $bindings = [];
        foreach ($oids as $oid) {
            $key = substr($oid, strlen(self::BASE));
            $column = substr($key, 0, strrpos($key, '.'));
            $row = (int) substr($key, strrpos($key, '.') + 1);
            $value = match ($column) {
                '4.2.1.4', '4.2.1.5', '4.2.1.6' => 24,
                '2.1.8' => 'AP8653',
                '2.1.6' => '7.1.4',
                '2.1.9' => 'pdu-serial',
                '2.1.13' => 'card-serial',
                '4.3.1.3' => '',
                '4.3.1.7', '4.3.1.8', '4.3.1.10', '4.3.1.15', '9.4.3.1.9', '9.4.3.1.10' => 'time',
                '9.4.3.1.3' => 'name',
                '9.4.3.1.12' => 'C13',
                '9.4.3.1.13' => 'link',
                '9.4.3.1.4' => ($row - 1) % 24 + 1,
                '9.2.3.1.5', '4.3.1.4' => 1,
                default => 29,
            };
            $bindings[] = [ltrim($oid, '.'), $this->overrides[$key] ?? $value];
        }
        return $this->respond === null ? array_reverse($bindings) : ($this->respond)($bindings, count($this->calls));
    }

    public function set(string $oid, int|string $value): void
    {
        $this->writes[] = [substr($oid, strlen(self::BASE)), $value];
        if ($this->failure) {
            throw $this->failure;
        }
    }

    public function clear(): void
    {
        $this->calls = [];
    }

    public function sizes(): array
    {
        return array_map('count', array_column($this->calls, 'oids'));
    }

    public function unique(): int
    {
        return count(array_unique(array_merge(...array_column($this->calls, 'oids'))));
    }
}
