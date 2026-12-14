<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Internal;

use DateTimeImmutable;
use InvalidArgumentException;
use Sunfox\ApcPdu\AuthenticationException;
use Sunfox\ApcPdu\ConnectionException;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\Dto\ReadBatchTiming;
use Sunfox\ApcPdu\Dto\ReadError;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\InventoryMismatchException;
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\AmbiguousOutletAddressException;
use Sunfox\ApcPdu\Protocol\Clock;
use Sunfox\ApcPdu\Protocol\ConfiguredProvider;
use Sunfox\ApcPdu\Protocol\Field;
use Sunfox\ApcPdu\Protocol\Property;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\Protocol\TooBigException;
use Sunfox\ApcPdu\ResetStatus;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\UnsupportedOperationException;

/** @internal State and deadline of a single logical read, including capability discovery. */
final class Series
{
    public readonly DateTimeImmutable $startedAt;
    private readonly float $start;
    public readonly Clock $clock;
    public array $device = [];
    public array $outlets = [];
    /** @var list<OutletMetric> */
    public array $unsupported = [];
    /** @var list<ReadBatchTiming> */
    public array $batches = [];
    /** @var list<ReadError> */
    public array $errors = [];
    private array $measured = [];
    private array $limits = [];
    /** Longest observed string by metric in this series, used only to size subsequent GETs. */
    private array $lengths = [];
    private array $resets = [];
    private bool $missedReset = false;
    private bool $hasMeasurement = false;
    private array $hasReading = [];
    private ?PduException $stopped = null;
    private int $lastOutletBatch = -1;
    private int $lastResetBatch = -1;

    public function __construct(
        private readonly DeviceContext $context,
        private readonly ?int $timeBudgetMs = null,
        private readonly bool $allowPartial = false,
    ) {
        $context->guard();
        $this->clock = $context->options->clock;
        $this->start = $this->clock->milliseconds();
        $this->startedAt = $this->clock->now();
        if ($timeBudgetMs !== null && $timeBudgetMs <= 0) {
            throw new InvalidArgumentException('Time budget must be positive.');
        }
    }

    public function duration(): float
    {
        return $this->clock->milliseconds() - $this->start;
    }

    public function measuredAt(int $number = 0): ?DateTimeImmutable
    {
        $ids = $this->measured[$number] ?? [];
        return isset($this->hasReading[$number]) && count($ids) === 1
            ? $this->batches[array_key_first($ids)]->measuredAt : null;
    }

    public function resetStatus(): ResetStatus
    {
        $valid = array_unique(array_filter($this->resets, static fn($time) => $time !== null));
        return match (true) {
            count($valid) > 1 => ResetStatus::Changed,
            $this->missedReset => ResetStatus::Unverified,
            !$valid => ResetStatus::Unavailable,
            in_array(null, $this->resets, true) => ResetStatus::Unverified,
            default => ResetStatus::Consistent,
        };
    }

    public function resetTime(): ?string
    {
        return $this->resetStatus() === ResetStatus::Consistent ? $this->resets[0] : null;
    }

    /** @param list<ReadBatch> $plan */
    public function run(array $plan): void
    {
        foreach ($plan as $batch) {
            $this->execute($batch);
        }
        // A repaired measurement may fall after the final in-batch observation.
        if (
            isset($batch) && in_array($batch->operation, ['snapshot', 'telemetry'], true)
            && $this->lastResetBatch >= 0 && $this->lastOutletBatch > $this->lastResetBatch
            && !$this->missedReset
        ) {
            $this->execute($this->context->planner->device($batch->operation, [OutletMetric::EnergyStartTime]));
        }
    }

    private function execute(ReadBatch $batch, bool $repair = false): void
    {
        $kind = $batch->operation . ($batch->outletCount !== null ? '-outlets' : '-device');
        $size = count($batch->fields);
        $limit = $this->limits[$kind] ?? PHP_INT_MAX;
        if ($size > $limit || $this->longResponse($batch)) {
            $split = min($limit, intdiv($size + 1, 2));
            // Splitting the first in-batch check must still bracket the measurements.
            if (
                !$repair && $this->lastResetBatch < 0 && !$this->missedReset
                && in_array($batch->operation, ['snapshot', 'telemetry'], true)
                && $batch->fields[$size - 1]->metric === OutletMetric::EnergyStartTime
            ) {
                $this->execute($this->context->planner->device($batch->operation, [OutletMetric::EnergyStartTime]));
            }
            foreach (array_chunk($batch->fields, $split) as $fields) {
                $this->execute($batch->subset($fields), $repair);
            }
            return;
        }
        $options = $this->context->options;
        if ($this->timeBudgetMs !== null) {
            $batch = $batch->withDeadline($this->start + $this->timeBudgetMs);
        }
        $attempt = 0;
        while (true) {
            if ($this->stopped !== null) {
                $this->failBatch($batch, $this->stopped);
                return;
            }
            if (!$options->canStart($batch->deadlineMs)) {
                $message = "PDU $batch->pduIndex $batch->operation budget exhausted.";
                $this->failBatch($batch, new TimeoutException($message));
                return;
            }
            $start = $this->clock->milliseconds();
            $utc = $this->clock->now();
            try {
                $values = $this->context->provider->read($batch);
            } catch (PduException $cause) {
                $this->record($batch, $utc, $start, [], $cause);
                if ($cause instanceof TooBigException && $size > 1) {
                    $this->limits[$kind] = intdiv($size + 1, 2);
                    $this->execute($batch, $repair);
                    return;
                }
                if (
                    ($cause instanceof TimeoutException || $cause instanceof ConnectionException)
                    && $attempt++ < $options->retries
                ) {
                    continue;
                }
                $this->failBatch($batch, $cause);
                return;
            }
            break;
        }

        $missing = $accepted = $invalid = [];
        foreach ($batch->fields as $offset => $field) {
            if (!array_key_exists($offset, $values)) {
                $missing[] = $field;
                continue;
            }
            $value = $values[$offset];
            if ($value instanceof PduException) {
                $invalid[] = [$field, $value];
            } elseif (!$this->valid($field, $value)) {
                $invalid[] = [$field, $this->invalid($batch, $field)];
            } else {
                $this->accept($batch, $field, $value);
                $accepted[] = $field;
            }
        }
        $failure = $invalid[0][1] ?? ($missing ? $this->invalid($batch, $missing[0]) : null);
        $this->record($batch, $utc, $start, $accepted, $failure);
        foreach ($invalid as [$field, $cause]) {
            $this->fail($batch, $field, $cause);
        }
        if (!$missing) {
            return;
        }
        if ($repair) {
            foreach ($missing as $field) {
                $this->fail($batch, $field, $this->invalid($batch, $field));
            }
            return;
        }
        foreach (array_chunk($missing, 24) as $fields) {
            $this->execute($batch->subset($fields), true);
        }
    }

    private function longResponse(ReadBatch $batch): bool
    {
        if (count($batch->fields) < 2 || !in_array($batch->operation, ['inventory', 'snapshot'], true)) {
            return false;
        }
        // AP8653 observations give a conservative planning target, never a coverage limit.
        $bytes = 120 + 28 * count($batch->fields);
        foreach ($batch->fields as $field) {
            if ($field->metric instanceof OutletMetric && $field->metric->isString()) {
                $bytes += $this->lengths[$field->metric->value] ?? 0;
            }
        }
        return $bytes > 1350;
    }

    private function valid(Field $field, mixed $value): bool
    {
        $metric = $field->metric;
        return match (true) {
            $value === null => true,
            $metric->isString() => is_string($value),
            $metric === DeviceMetric::LoadStatus => $value instanceof LoadStatus,
            $metric === OutletMetric::State => $value instanceof PowerState,
            $metric instanceof Property, $metric->isInteger() => is_int($value) && $value >= 0,
            default => is_float($value) && is_finite($value),
        };
    }

    private function accept(ReadBatch $batch, Field $field, mixed $value): void
    {
        $metric = $field->metric;
        $number = $field->outletNumber;
        $id = count($this->batches);
        if ($metric === OutletMetric::EnergyStartTime) {
            $this->resets[] = $value;
            $this->lastResetBatch = $id;
            if ($batch->operation === 'snapshot' && $this->resets[0] !== $value) {
                throw new InvalidResponseException("Incompatible outlet reset times on PDU $batch->pduIndex.");
            }
            return;
        }
        if ($number === null) {
            if ($metric === DeviceMetric::OutletCount) {
                if ($value === null && $batch->operation === 'inventory') {
                    throw new InvalidResponseException("Unknown inventory count on PDU $batch->pduIndex.");
                }
                $this->context->checkCount($value);
            }
            $this->device[$metric->value] = $value;
        } else {
            if ($batch->operation === 'inventory' && $metric === OutletMetric::ReportedNumber) {
                $this->context->checkReportedNumber($number, $value);
            }
            if (is_string($value)) {
                $this->lengths[$metric->value] = max($this->lengths[$metric->value] ?? 0, strlen($value));
            }
            $this->outlets[$number][$metric->value] = $value;
            $this->lastOutletBatch = $id;
        }
        if ($batch->operation === 'telemetry' && $value !== null) {
            $this->measured[$number ?? 0][$id] = true;
            if ($metric !== DeviceMetric::EnergyStartTime) {
                $this->hasMeasurement = true;
                $this->hasReading[$number ?? 0] = true;
            }
        }
    }

    private function invalid(ReadBatch $batch, Field $field): InvalidResponseException
    {
        return new InvalidResponseException(
            "Invalid or missing $batch->operation response on PDU $batch->pduIndex for " . $field->label()
        );
    }

    private function failBatch(ReadBatch $batch, PduException $cause): void
    {
        foreach ($batch->fields as $field) {
            $this->fail($batch, $field, $cause);
        }
    }

    private function fail(ReadBatch $batch, Field $field, PduException $cause): void
    {
        if (
            !$this->allowPartial || $batch->operation !== 'telemetry'
            || $cause instanceof AuthenticationException || $cause instanceof InventoryMismatchException
            || $cause instanceof AmbiguousOutletAddressException || $cause instanceof UnsupportedOperationException
        ) {
            throw $cause;
        }
        if ($cause instanceof ConnectionException || $cause instanceof TimeoutException) {
            if (!$this->hasMeasurement) {
                throw $cause;
            }
            $this->stopped = $cause;
        }
        $operation = $field->outletNumber === null ? 'device' : 'outlet';
        if ($field->metric === OutletMetric::EnergyStartTime) {
            $this->missedReset = true;
            $operation = 'outletsReset';
        }
        $this->errors[] = new ReadError($cause, $operation, $batch->pduIndex, $field->outletNumber, [$field->metric]);
    }

    private function record(
        ReadBatch $batch,
        DateTimeImmutable $utc,
        float $start,
        array $accepted,
        ?PduException $failure,
    ): void {
        $duration = $this->clock->milliseconds() - $start;
        $midpoint = $utc->modify('+' . (int) round($duration * 500) . ' microseconds');
        $provider = $this->context->provider;
        [$data, $discovery] = $provider instanceof ConfiguredProvider ? $provider->lastRequests() : [null, null];
        $this->batches[] = new ReadBatchTiming(
            $utc,
            $this->clock->now(),
            $duration,
            $midpoint,
            $batch->operation,
            $batch->fields,
            $accepted,
            $failure,
            $data,
            $discovery,
        );
    }
}
