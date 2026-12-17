<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Console;

use DateTimeImmutable;
use Nette\CommandLine\Console;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\Dto\OutletStatus;
use Sunfox\ApcPdu\Dto\OutletTelemetry;
use Sunfox\ApcPdu\Dto\PduInventory;
use Sunfox\ApcPdu\Dto\PduTelemetry;
use Sunfox\ApcPdu\OutletMetric;
use UnitEnum;

/** @internal */
final readonly class Output
{
    public function __construct(private Console $out)
    {
    }

    public function details(string $title, object $reading): void
    {
        $this->out->writeLine($title, 'aqua');
        foreach (get_object_vars($reading) as $field => $value) {
            if ($field === 'unsupportedMetrics') {
                $this->unsupported($value);
                continue;
            }
            $this->out->writeLine(sprintf('%-24s %s', $field, self::value($value)));
        }
    }

    /** @param list<DeviceMetric|OutletMetric> $metrics */
    public function metrics(string $title, array $metrics, array $values): void
    {
        $this->out->writeLine($title, 'aqua');
        foreach ($metrics as $metric) {
            $value = $values[$metric->value];
            $unit = $value !== null && $metric->unit() !== '' ? ' ' . $metric->unit() : '';
            $this->out->writeLine(sprintf('%-24s %s%s', $metric->value, self::value($value), $unit));
        }
    }

    public function inventory(PduInventory $inventory): void
    {
        $this->out->writeLine("PDU $inventory->pduIndex inventory", 'aqua');
        $format = '%6s  %-12s  %11s  %11s  %11s  %-16s  %s';
        $header = sprintf($format, 'Outlet', 'Type', 'Low (W)', 'Near (W)', 'Over (W)', 'Name', 'Link');
        $this->out->writeLine($header, 'gray');
        foreach ($inventory->outlets as $item) {
            $this->out->writeLine(sprintf(
                $format,
                $item->number,
                self::value($item->outletType),
                self::value($item->lowLoadThresholdW),
                self::value($item->nearOverloadThresholdW),
                self::value($item->overloadThresholdW),
                self::value($item->name),
                self::value($item->externalLink),
            ));
        }
        $this->unsupported($inventory->outlets[1]->unsupportedMetrics ?? []);
    }

    public function telemetry(PduTelemetry $sample): void
    {
        if ($sample->device !== null) {
            $this->details("PDU $sample->pduIndex telemetry", $sample->device);
        }
        $this->out->writeLine('Complete                 ' . ($sample->isComplete ? 'yes' : 'no'));
        $this->out->writeLine('Outlet reset status      ' . $sample->outletsResetStatus->name);
        $this->out->writeLine('Outlet energy start      ' . self::value($sample->outletsEnergyStartTime));
        $this->outlets($sample->outlets);
    }

    /** @param array<int, OutletStatus|OutletTelemetry> $outlets */
    public function outlets(array $outlets): void
    {
        $this->out->writeLine();
        $format = '%6s  %-11s  %11s  %11s  %12s';
        $first = reset($outlets);
        $header = sprintf($format, 'Outlet', 'State', 'Power (W)', 'Current (A)', 'Energy (kWh)');
        $this->out->writeLine($header . ($first instanceof OutletStatus ? '     Peak (W)  Name' : ''), 'gray');
        foreach ($outlets as $item) {
            $line = sprintf(
                $format,
                $item->number,
                self::value($item->state),
                self::value($item->powerW),
                self::value($item->currentA),
                self::value($item->energyKwh),
            );
            if ($item instanceof OutletStatus) {
                $line .= sprintf('  %11s  %s', self::value($item->peakPowerW), self::value($item->name));
            }
            $this->out->writeLine($line);
        }
        $this->unsupported($first->unsupportedMetrics ?? []);
    }

    private function unsupported(array $metrics): void
    {
        if ($metrics !== []) {
            $names = implode(', ', array_column($metrics, 'value'));
            $this->out->writeLine('Unsupported metrics      ' . $names, 'yellow');
        }
    }

    public static function value(mixed $value): string
    {
        return match (true) {
            $value === null => 'unavailable',
            $value === '' => '""',
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeImmutable => $value->format(DATE_ATOM),
            is_string($value) => preg_replace('/\p{Cc}+/u', ' ', $value) ?? '[invalid text]',
            default => (string) $value,
        };
    }
}
