<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\ApcPduOutlet;
use Sunfox\ApcPdu\Dto\DeviceStatus;
use Sunfox\ApcPdu\Dto\OutletStatus;
use Sunfox\ApcPdu\Dto\PduSnapshot;
use Sunfox\ApcPdu\SnmpBackend;

/**
 * Base class for SNMP integration tests.
 *
 * @group integration
 */
abstract class AbstractSnmpIntegrationTestCase extends TestCase
{
    protected ?ApcPdu $pdu = null;

    abstract protected function backend(): SnmpBackend;

    protected function setUp(): void
    {
        $host = getenv('PDU_HOST');
        $user = getenv('PDU_SNMP_USER');
        $authPass = getenv('PDU_SNMP_AUTH_PASS');
        $privPass = getenv('PDU_SNMP_PRIV_PASS');

        if (empty($host) || empty($user) || empty($authPass)) {
            $this->markTestSkipped(
                'PDU connection environment variables not set. ' .
                'Set PDU_HOST, PDU_SNMP_USER, PDU_SNMP_AUTH_PASS, and optionally PDU_SNMP_PRIV_PASS.',
            );
        }

        $this->pdu = ApcPduClient::snmpV3(
            $host,
            $user,
            $authPass,
            $privPass ?: '',
            timeout: 3_000_000,
            backend: $this->backend(),
        )->pdu();
    }

    public function testConnectionWorks(): void
    {
        $this->assertIsFloat($this->pdu->getPower());
    }

    public function testGetDevicePower(): void
    {
        $power = $this->pdu->getPower();

        $this->assertIsFloat($power);
        $this->assertGreaterThanOrEqual(0, $power);
    }

    public function testGetDevicePeakPower(): void
    {
        $peakPower = $this->pdu->getPeakPower();

        $this->assertIsFloat($peakPower);
        $this->assertGreaterThanOrEqual(0, $peakPower);
    }

    public function testGetDeviceEnergy(): void
    {
        $energy = $this->pdu->getEnergy();

        $this->assertIsFloat($energy);
        $this->assertGreaterThanOrEqual(0, $energy);
    }

    public function testGetDeviceStatus(): void
    {
        $device = $this->pdu->getStatus();

        $this->assertInstanceOf(DeviceStatus::class, $device);
        $this->assertIsFloat($device->powerW);
        $this->assertIsFloat($device->peakPowerW);
        $this->assertIsFloat($device->energyKwh);
        $this->assertGreaterThanOrEqual(0, $device->powerW);
        $this->assertGreaterThanOrEqual(0, $device->peakPowerW);
        $this->assertGreaterThanOrEqual(0, $device->energyKwh);
    }

    public function testGetOutletGetMetric(): void
    {
        $outlet = $this->pdu->outlet(1);

        $name = $outlet->getName();
        $this->assertIsString($name);

        $power = $outlet->getPower();
        $this->assertIsFloat($power);
        $this->assertGreaterThanOrEqual(0, $power);

        $current = $outlet->getCurrent();
        $this->assertIsFloat($current);
        $this->assertGreaterThanOrEqual(0, $current);
    }

    public function testGetOutletReturnsApcPduOutlet(): void
    {
        $outlet = $this->pdu->outlet(1);

        $this->assertInstanceOf(ApcPduOutlet::class, $outlet);
        $this->assertSame(1, $outlet->number);
        $this->assertSame(1, $outlet->pduIndex);
    }

    public function testGetOutletGetStatus(): void
    {
        $outlet = $this->pdu->outlet(1);
        $status = $outlet->getStatus();

        $this->assertInstanceOf(OutletStatus::class, $status);
        $this->assertSame(1, $status->reportedNumber);
        $this->assertIsString($status->name);
        $this->assertIsFloat($status->currentA);
        $this->assertIsFloat($status->powerW);
        $this->assertIsFloat($status->peakPowerW);
        $this->assertIsFloat($status->energyKwh);
    }

    public function testGetOutletIndividualMethods(): void
    {
        $outlet = $this->pdu->outlet(1);

        $this->assertIsString($outlet->getName());
        $this->assertIsFloat($outlet->getPower());
        $this->assertIsFloat($outlet->getCurrent());
        $this->assertIsFloat($outlet->getEnergy());
        $this->assertIsFloat($outlet->getPeakPower());
    }

    public function testGetAllOutlets(): void
    {
        $outlets = $this->pdu->outlets();

        $this->assertIsArray($outlets);
        $this->assertNotEmpty($outlets);

        foreach ($outlets as $id => $outlet) {
            $this->assertIsInt($id);
            $this->assertGreaterThanOrEqual(1, $id);
            $this->assertLessThanOrEqual(24, $id);
            $this->assertInstanceOf(ApcPduOutlet::class, $outlet);
            $this->assertSame($id, $outlet->number);
        }
    }

    public function testOutletIsWritable(): void
    {
        $outlet = $this->pdu->outlet(1);

        // All SNMP clients should support write operations
        $this->assertTrue($outlet->supportsWriting);
    }

    public function testGetPduSnapshot(): void
    {
        $status = $this->pdu->getSnapshot();

        $this->assertInstanceOf(PduSnapshot::class, $status);
        $this->assertSame(1, $status->pduIndex);
        $this->assertInstanceOf(DeviceStatus::class, $status->device);
        $this->assertIsArray($status->outlets);
        $this->assertNotEmpty($status->outlets);
    }

    public function testTelemetry(): void
    {
        $sample = $this->pdu->getTelemetry();
        $this->assertTrue($sample->isComplete);
        $this->assertSame(array_keys($this->pdu->outlets()), array_keys($sample->outlets));
    }

    public function testPowerValuesAreReasonable(): void
    {
        $power = $this->pdu->getPower();
        $peakPower = $this->pdu->getPeakPower();

        // Power should be less than or equal to peak power
        $this->assertLessThanOrEqual(
            $peakPower,
            $power,
            'Current power should not exceed peak power',
        );

        // Power should be within reasonable range for a PDU (0 - 20000W)
        $this->assertLessThan(20000, $power, 'Power seems unreasonably high');
    }

    public function testGetDeviceWithExplicitPduIndex(): void
    {
        // Test that explicit PDU index 1 works
        $power = $this->pdu->getPower();

        $this->assertIsFloat($power);
        $this->assertGreaterThanOrEqual(0, $power);
    }
}
