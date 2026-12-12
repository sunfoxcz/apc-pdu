<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Ssh;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Ssh\SshProvider;

final class SshProviderTest extends TestCase
{
    public function testGuestCommandsAndPartialReadings(): void
    {
        $provider = new SshProvider('unused', '', '', 12, execute: fn(string $command) => match ($command) {
            'devReading power' => "E000: Success\n0.1 kW\n",
            'devReading 2:power' => "E000: Success\n0 W\n",
            'devReading 2:energy' => "E000: Success\n25 kWh\n",
            'devReading 2:appower' => "E000: Success\n0.2 kVA\n",
            'devReading 2:pf' => "E001: Failure\n",
            'olName 17' => "17: Rack: Server\nE000: Success\n",
            'olReading 17 current' => "17: Rack: Server: 0 A\nE000: Success\n",
            'olReading 17 power' => "17: Rack: Server: 3 W\nE001: Failure\n",
            'olReading 17 energy' => "17: Rack: Server: 12.5 kWh\nE000: Success\n",
            default => $this->fail("Unexpected command {$command}"),
        });
        $pdu = new ApcPdu($provider);
        $this->assertSame(100.0, $pdu->getDevice(DeviceMetric::Power));
        $device = $pdu->getDeviceStatus(2);
        $this->assertSame(0.0, $device->powerW);
        $this->assertSame(25.0, $device->energyKwh);
        $this->assertSame(200.0, $device->apparentPowerVa);
        $this->assertSame(-1.0, $device->powerFactor);
        $outlet = $pdu->getOutlet(5, 2)->getStatus();
        $this->assertSame(5, $outlet->index);
        $this->assertSame('Rack: Server', $outlet->name);
        $this->assertSame(0.0, $outlet->currentA);
        $this->assertSame(-1.0, $outlet->powerW);
        $this->assertSame(12.5, $outlet->energyKwh);
        $this->assertSame(PowerState::Unknown, $outlet->state);
    }

    #[TestWith([0, 1, OutletMetric::Name])]
    #[TestWith([5, 1, OutletMetric::Name])]
    #[TestWith([1, 0, OutletMetric::Name])]
    #[TestWith([1, 25, OutletMetric::Name])]
    #[TestWith([1, 1, OutletMetric::State])]
    public function testInvalidOutletRequestsNeverExecute(int $row, int $outlet, OutletMetric $metric): void
    {
        $provider = new SshProvider('unused', '', '', execute: fn() => $this->fail('Unexpected CLI command'));
        $this->expectException(PduException::class);
        $provider->getOutletMetric($metric, $row, $outlet);
    }

    public function testAllCommandsFailingDoesNotProduceAnEmptyStatus(): void
    {
        $provider = new SshProvider('unused', '', '', execute: static fn() => throw new PduException('Offline'));
        $this->expectExceptionMessage('Offline');
        $provider->getDeviceMetricsBatch(1);
    }
}
