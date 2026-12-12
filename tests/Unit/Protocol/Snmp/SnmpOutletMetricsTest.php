<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\OutletCommand;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PduOutletMetric;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV1Provider;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV3Provider;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpWritableClientInterface;

final class SnmpOutletMetricsTest extends TestCase
{
    #[TestWith(['getV1'])]
    #[TestWith(['getV3'])]
    public function testSingleAndBatchReadsUseCorrectGuestRows(string $method): void
    {
        $base = '.1.3.6.1.4.1.318.1.1.26';
        $values = [
            $base . '.9.4.3.1.1.17' => '17',
            $base . '.9.4.3.1.2.17' => '2',
            $base . '.9.4.3.1.3.17' => 'STRING: "Rack"',
            $base . '.9.4.3.1.4.17' => '5',
            $base . '.9.2.3.1.5.17' => 'off(1)',
            $base . '.9.4.3.1.6.17' => '13',
            $base . '.9.4.3.1.7.17' => '0',
            $base . '.9.4.3.1.8.17' => '240',
            $base . '.9.4.3.1.9.17' => 'yesterday',
            $base . '.9.4.3.1.10.17' => 'last week',
            $base . '.9.4.3.1.11.17' => '126',
            $base . '.4.3.1.15.2' => 'last month',
            $base . '.9.4.3.1.12.17' => 'IEC C13',
            $base . '.9.4.3.1.13.17' => 'https://example.com',
        ];
        $client = $this->createMock(SnmpClientInterface::class);
        $client->method($method)->willReturnCallback(static fn(string $oid) => $values[$oid]);
        $client->expects($this->once())->method($method . 'Batch')
            ->with($this->equalToCanonicalizing(array_keys($values)))
            ->willReturn(array_reverse($values));
        $pdu = new ApcPdu($method === 'getV1'
            ? new SnmpV1Provider($client, 'public', 12)
            : new SnmpV3Provider($client, 'user', '', outletsPerPdu: 12));

        $outlet = $pdu->getOutlet(5, 2);
        $status = $outlet->getStatus();
        $this->assertSame(17, $status->moduleIndex);
        $this->assertSame(2, $status->pduIndex);
        $this->assertSame(5, $status->index);
        $this->assertSame('Rack', $status->name);
        $this->assertSame(1.3, $status->currentA);
        $this->assertSame(0.0, $status->powerW);
        $this->assertSame(240.0, $status->peakPowerW);
        $this->assertSame(12.6, $status->energyKwh);
        $this->assertSame('last month', $status->energyStartTime);
        $this->assertSame(PowerState::Off, $status->state);
        $this->assertSame($status->state, $outlet->getState());
        $this->assertSame($status->currentA, $outlet->getCurrent());
        $this->assertSame($status->energyKwh, $outlet->getEnergy());
        $this->assertSame($status->energyStartTime, $outlet->getMetric(OutletMetric::EnergyStartTime));
        $this->assertSame($status->externalLink, $outlet->getExternalLink());
    }

    #[TestWith(['setV1'])]
    #[TestWith(['setV3'])]
    public function testGuestThresholdsAndReboot(string $method): void
    {
        $client = $this->createMock(SnmpWritableClientInterface::class);
        $writes = [];
        $client->expects($this->exactly(4))->method($method)
            ->willReturnCallback(static function (...$args) use (&$writes): void {
                $writes[] = $args;
            });
        $pdu = new ApcPdu($method === 'setV1'
            ? new SnmpV1Provider($client, 'private')
            : new SnmpV3Provider($client, 'user', 'pass', 'priv', 'MD5', 'DES'));
        $outlet = $pdu->getOutlet(5, 2);
        $outlet->setLowLoadThreshold(0);
        $outlet->setNearOverloadThreshold(400);
        $outlet->setOverloadThreshold(500);
        $outlet->setState(OutletCommand::Reboot);

        $auth = $method === 'setV1' ? ['private'] : ['user', 'authPriv', 'MD5', 'pass', 'DES', 'priv'];
        $this->assertSame([
            ['.1.3.6.1.4.1.318.1.1.26.9.4.1.1.5.29', 'i', '0', ...$auth],
            ['.1.3.6.1.4.1.318.1.1.26.9.4.1.1.6.29', 'i', '400', ...$auth],
            ['.1.3.6.1.4.1.318.1.1.26.9.4.1.1.7.29', 'i', '500', ...$auth],
            ['.1.3.6.1.4.1.318.1.1.26.9.2.4.1.5.29', 'i', '3', ...$auth],
        ], $writes);
    }

    public function testUnknownMetricFailsBeforeReading(): void
    {
        $client = $this->createMock(SnmpClientInterface::class);
        $client->expects($this->never())->method('getV1');
        $metric = $this->createStub(PduOutletMetric::class);
        $metric->method('value')->willReturn('unsupported');
        $this->expectException(PduException::class);
        (new SnmpV1Provider($client))->getOutletMetric($metric, 1, 1);
    }
}
