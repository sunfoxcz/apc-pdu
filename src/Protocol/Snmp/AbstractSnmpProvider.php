<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletCommand;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PduOutletMetric;
use Sunfox\ApcPdu\Protocol\WritableProtocolProviderInterface;

/** @internal */
abstract class AbstractSnmpProvider implements WritableProtocolProviderInterface
{
    private ApcAp8xxxOidMap $oidMap;
    private SnmpResponseParser $parser;

    abstract protected function read(string $oid): string;

    /**
     * @param list<string> $oids
     * @return array<string, string>
     */
    abstract protected function readBatch(array $oids): array;

    abstract protected function write(string $oid, string $type, string $value): void;

    protected function __construct(
        protected readonly SnmpClientInterface $client,
        private readonly int $outletsPerPdu,
    ) {
        $this->oidMap = new ApcAp8xxxOidMap();
        $this->parser = new SnmpResponseParser();
    }

    public function getDeviceMetric(DeviceMetric $metric, int $pduIndex): float|int|string
    {
        $oid = $this->oidMap->deviceOid($metric, $pduIndex);
        $raw = $this->read($oid);

        return $this->parser->parseMetric($metric, $raw, $this->oidMap);
    }

    /**
     * @inheritDoc
     */
    public function getDeviceMetricsBatch(int $pduIndex): array
    {
        $metrics = [];

        foreach (DeviceMetric::cases() as $metric) {
            $oid = $this->oidMap->deviceOid($metric, $pduIndex);
            $metrics[$oid] = $metric;
        }

        $rawResults = $this->readBatch(array_keys($metrics));

        return $this->parser->parseBatch($metrics, $rawResults, $this->oidMap);
    }

    public function getOutletMetric(PduOutletMetric $metric, int $pduIndex, int $outletNumber): float|int|string
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $oid = $this->oidMap->outletOid($metric, $index, $pduIndex);
        $raw = $this->read($oid);

        return $this->parser->parseMetric($metric, $raw, $this->oidMap);
    }

    /**
     * @inheritDoc
     */
    public function getOutletMetricsBatch(int $pduIndex, int $outletNumber): array
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);

        $metrics = [];

        foreach (OutletMetric::cases() as $metric) {
            $oid = $this->oidMap->outletOid($metric, $index, $pduIndex);
            $metrics[$oid] = $metric;
        }

        $rawResults = $this->readBatch(array_keys($metrics));

        return $this->parser->parseBatch($metrics, $rawResults, $this->oidMap);
    }

    public function getHost(): string
    {
        return $this->client->getHost();
    }

    public function getOutletsPerPdu(): int
    {
        return $this->outletsPerPdu;
    }

    public function setOutletName(int $pduIndex, int $outletNumber, string $name): void
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $this->write($this->oidMap->outletNameConfigOid($index), 's', $name);
    }

    public function setOutletState(
        int $pduIndex,
        int $outletNumber,
        OutletCommand $command,
    ): void {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $this->write($this->oidMap->outletStateControlOid($index), 'i', (string) $command->value);
    }

    public function setOutletExternalLink(int $pduIndex, int $outletNumber, string $url): void
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $this->write($this->oidMap->outletExternalLinkConfigOid($index), 's', $url);
    }

    public function setOutletLowLoadThreshold(int $pduIndex, int $outletNumber, int $threshold): void
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $this->write($this->oidMap->outletLowLoadThresholdConfigOid($index), 'i', (string) $threshold);
    }

    public function setOutletNearOverloadThreshold(int $pduIndex, int $outletNumber, int $threshold): void
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $this->write($this->oidMap->outletNearOverloadThresholdConfigOid($index), 'i', (string) $threshold);
    }

    public function setOutletOverloadThreshold(int $pduIndex, int $outletNumber, int $threshold): void
    {
        $index = $this->outletIndex($pduIndex, $outletNumber);
        $this->write($this->oidMap->outletOverloadThresholdConfigOid($index), 'i', (string) $threshold);
    }

    public function resetDevicePeakPower(int $pduIndex): void
    {
        $this->write($this->oidMap->devicePeakPowerResetOid($pduIndex), 'i', '2');
    }

    public function resetDeviceEnergy(int $pduIndex): void
    {
        $this->write($this->oidMap->deviceEnergyResetOid($pduIndex), 'i', '2');
    }

    public function resetOutletsEnergy(int $pduIndex): void
    {
        $this->write($this->oidMap->outletsEnergyResetOid($pduIndex), 'i', '2');
    }

    public function resetOutletsPeakPower(int $pduIndex): void
    {
        $this->write($this->oidMap->outletsPeakPowerResetOid($pduIndex), 'i', '2');
    }

    public function isWritable(): bool
    {
        return $this->client instanceof SnmpWritableClientInterface;
    }

    protected function writableClient(): SnmpWritableClientInterface
    {
        if (!$this->client instanceof SnmpWritableClientInterface) {
            throw new PduException('SNMP client does not support write operations');
        }

        return $this->client;
    }

    private function outletIndex(int $pduIndex, int $outletNumber): int
    {
        return $this->oidMap->outletToSnmpIndex($pduIndex, $outletNumber, $this->outletsPerPdu);
    }
}
