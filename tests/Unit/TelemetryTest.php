<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\AccessDeniedException;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\AuthenticationException;
use Sunfox\ApcPdu\ConnectionException;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\OutletMetric as O;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Clock;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\ResetStatus;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\UnsupportedOperationException;

final class TelemetryTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOneOutletDenied(bool $partial): void
    {
        $provider = new FakeProvider();
        $provider->respond = static function (ReadBatch $batch, array $values) {
            foreach ($batch->fields as $i => $field) {
                if ($field->metric === O::Current && $field->outletNumber === 17) {
                    $values[$i] = new AccessDeniedException();
                }
            }
            return $values;
        };
        if (!$partial) {
            $this->expectException(AccessDeniedException::class);
        }
        $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(allowPartial: $partial);
        self::assertCount(8, $provider->reads);
        self::assertFalse($sample->isComplete);
        self::assertCount(1, $sample->errors);
        self::assertSame(17, $sample->errors[0]->outletNumber);
        self::assertSame([O::Current], $sample->errors[0]->metrics);
        self::assertNull($sample->outlets[17]->currentA);
        self::assertSame(0.0, $sample->outlets[17]->powerW);
        self::assertSame(0.0, $sample->outlets[18]->currentA);
    }

    #[TestWith([0, ResetStatus::Consistent])]
    #[TestWith([1, ResetStatus::Changed])]
    #[TestWith([2, ResetStatus::Unavailable])]
    #[TestWith([3, ResetStatus::Unverified])]
    #[TestWith([4, ResetStatus::Changed])]
    public function testResetCoverage(int $mode, ResetStatus $expected): void
    {
        $provider = new FakeProvider(12);
        $provider->respond = static function (ReadBatch $batch, array $values, int $call) use ($mode) {
            if ($call === 5 && $mode === 4) {
                throw new TimeoutException();
            }
            foreach ($batch->fields as $i => $field) {
                if ($field->metric === O::EnergyStartTime) {
                    $values[$i] = match ($mode) {
                        1, 4 => "time$call",
                        2 => null,
                        3 => $call % 2 === 1 ? null : 'time',
                        default => 'time',
                    };
                }
            }
            return $values;
        };
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        $sample = $pdu->getTelemetry(allowPartial: $mode === 4);
        self::assertSame($mode !== 4, $sample->isComplete);
        self::assertSame($sample->errors === [], $sample->isComplete);
        self::assertSame($expected, $sample->outletsResetStatus);
        self::assertSame($mode === 0 ? 'time' : null, $sample->outletsEnergyStartTime);
        self::assertSame(0.0, $sample->outlets[1]->powerW);
        self::assertCount(5, $provider->reads);
        if ($mode === 4) {
            self::assertNull($sample->outlets[9]->powerW);
            self::assertInstanceOf(TimeoutException::class, $sample->errors[0]->cause);
            return;
        }
        if ($mode === 1 || $mode === 3) {
            $this->expectException(InvalidResponseException::class);
        }
        $snapshot = $pdu->getSnapshot();
        self::assertSame($sample->outletsEnergyStartTime, $snapshot->outlets[1]->energyStartTime);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    public function testNoMeasurementBeforeOutage(int $at): void
    {
        $provider = new FakeProvider(options: new ReadOptions(bulkRows: 12));
        $provider->respond = static fn($batch, $values, $call) => $call === $at
            ? throw new ConnectionException() : $values;
        $this->expectException(ConnectionException::class);
        ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(includeDevice: false, allowPartial: true);
    }

    #[TestWith([null, 0.0])]
    #[TestWith([PowerState::Off])]
    #[TestWith([null])]
    public function testOneValidMeasurementBeforeOutage(?PowerState $state = null, ?float $power = null): void
    {
        $provider = new FakeProvider(12);
        $provider->respond = static function ($batch, $values, $call) use ($power, $state) {
            if ($call === 1) {
                return $values;
            }
            if ($call === 3) {
                throw new ConnectionException();
            }
            return [0 => $power, 3 => $state, 16 => 'time'] + array_fill(0, 17, null);
        };
        if ($power === null && $state === null) {
            $this->expectException(ConnectionException::class);
        }
        $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(includeDevice: false, allowPartial: true);
        self::assertFalse($sample->isComplete);
        self::assertSame($power, $sample->outlets[1]->powerW);
        self::assertSame($state, $sample->outlets[1]->state);
        self::assertNull($sample->outlets[12]->measuredAt);
        self::assertCount(34, $sample->errors);
        self::assertCount(3, $provider->reads);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFinalResetRetriesOnly(bool $exhausted): void
    {
        $provider = new FakeProvider(options: new ReadOptions(retries: 3, bulkRows: 12));
        $provider->respond = static fn($batch, $values, $call) => $call >= 5 && ($exhausted || $call < 8)
            ? throw new TimeoutException() : $values;
        try {
            $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry();
            self::assertFalse($exhausted);
            self::assertTrue($sample->isComplete);
            self::assertCount(8, $sample->batches);
            self::assertInstanceOf(TimeoutException::class, $sample->batches[4]->failure);
        } catch (TimeoutException) {
            self::assertTrue($exhausted);
        }
        self::assertSame([3, 6, 48, 48, 1, 1, 1, 1], array_map(fn($b) => count($b->fields), $provider->reads));
    }

    public function testUnsupportedAndUnknownSwitching(): void
    {
        $provider = new FakeProvider();
        $provider->respond = static fn($batch, $values, $call) => $call === 1 ? [24, 24, 0] : $values;
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        $sample = $pdu->getTelemetry();
        self::assertTrue($sample->isComplete);
        self::assertSame([O::State], $sample->outlets[1]->unsupportedMetrics);
        self::assertNull($sample->outlets[1]->state);
        self::assertNull($pdu->outlet(1)->getStatus()->state);
        $this->expectException(UnsupportedOperationException::class);
        $pdu->outlet(1)->getState();
    }

    public function testAuthenticationIsFatalEvenAfterMeasurements(): void
    {
        $provider = new FakeProvider();
        $provider->respond = static fn($b, $v, $n) => $n === 3 ? throw new AuthenticationException() : $v;
        $this->expectException(AuthenticationException::class);
        ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(allowPartial: true);
    }

    #[TestWith([9])]
    #[TestWith([15])]
    #[TestWith([25])]
    public function testBudgetIncludesCapabilitiesAndSkippedBatches(int $budget): void
    {
        $clock = new class extends Clock {
            public float $now = 0;
            public function milliseconds(): float
            {
                return $this->now;
            }
        };
        $provider = new FakeProvider(options: new ReadOptions(10000, clock: $clock));
        $provider->respond = static function ($batch, $values) use ($clock) {
            $clock->now += 10;
            return $values;
        };
        try {
            $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(
                allowPartial: true,
                timeBudgetMs: $budget,
            );
            self::assertSame(25, $budget);
            self::assertSame(20.0, $sample->durationMs);
            self::assertFalse($sample->isComplete);
            self::assertCount(102, $sample->errors);
            self::assertSame(0.0, $sample->device->powerW);
        } catch (TimeoutException) {
            self::assertLessThan(20, $budget);
        }
        self::assertCount(intdiv($budget, 10), $provider->reads);
    }

    public function testSnapshotRetriesOnlyTheFailedGroup(): void
    {
        $provider = new FakeProvider(8, new ReadOptions(retries: 1));
        $provider->respond = static fn($batch, $values, $call) => $call === 4 ? throw new TimeoutException() : $values;
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        self::assertCount(8, $pdu->getSnapshot()->outlets);
        self::assertSame(
            [null, null, 1, 3, 3, 5, 7],
            array_map(fn($batch) => $batch->fields[0]->outletNumber, $provider->reads),
        );
    }

    public function testMissingMeasurementStaysMissingEvenWithRetries(): void
    {
        $provider = new FakeProvider(4, new ReadOptions(retries: 3));
        $provider->respond = static function ($batch, $values, $call) {
            if ($call === 3) {
                unset($values[0]);
                $values[1] = 1.2;
                $values[3] = PowerState::On;
            }
            return $values;
        };
        $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(allowPartial: true);
        self::assertFalse($sample->isComplete);
        self::assertCount(1, $sample->errors);
        self::assertSame([O::Power], $sample->errors[0]->metrics);
        self::assertNull($sample->outlets[1]->powerW);
        self::assertSame(1.2, $sample->outlets[1]->currentA);
        self::assertSame(PowerState::On, $sample->outlets[1]->state);
        self::assertSame($sample->batches[2]->measuredAt, $sample->outlets[1]->measuredAt);
        self::assertCount(3, $provider->reads);
    }

    #[TestWith(['getTelemetry', false])]
    #[TestWith(['getSnapshot', false])]
    #[TestWith(['getTelemetry', true])]
    public function testMissingResetInFirstOutletBatchCannotBeRepaired(string $method, bool $partial): void
    {
        $provider = new FakeProvider(8, new ReadOptions(retries: 2));
        $provider->respond = static function (ReadBatch $batch, array $values, int $call) {
            foreach ($batch->fields as $i => $field) {
                if ($field->metric === O::EnergyStartTime && $call === 3) {
                    unset($values[$i]);
                }
            }
            return $values;
        };
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        if (!$partial) {
            try {
                $pdu->$method();
                self::fail('A missing initial reset check must fail a strict read.');
            } catch (InvalidResponseException) {
                self::assertCount(3, $provider->reads);
            }
            return;
        }
        $sample = $pdu->getTelemetry(allowPartial: true);
        self::assertCount(4, $provider->reads);
        self::assertFalse($sample->isComplete);
        self::assertSame(ResetStatus::Unverified, $sample->outletsResetStatus);
        self::assertNull($sample->outletsEnergyStartTime);
        self::assertSame('outletsReset', $sample->errors[0]->operation);
        self::assertSame(0.0, $sample->outlets[1]->powerW);
        self::assertSame(0.0, $sample->outlets[8]->powerW);
    }

    public function testAValidFinalTimeCannotReplaceMissingInitialCheck(): void
    {
        $provider = new FakeProvider(options: new ReadOptions(bulkRows: 12));
        $provider->respond = static function ($batch, $values, $call) {
            if ($call === 2) {
                array_pop($values);
            }
            return $values;
        };
        $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(allowPartial: true);
        self::assertFalse($sample->isComplete);
        self::assertNull($sample->outletsEnergyStartTime);
        self::assertSame(ResetStatus::Unverified, $sample->outletsResetStatus);
        self::assertSame([3, 6, 48, 48, 1], array_map(fn($b) => count($b->fields), $provider->reads));
        self::assertSame('outletsReset', $sample->errors[0]->operation);
    }

    public function testLaterConflictingTimesProveAChangeDespiteMissingFirstCheck(): void
    {
        $provider = new FakeProvider(12);
        $provider->respond = static function (ReadBatch $batch, array $values, int $call) {
            if ($call === 2) {
                array_pop($values);
            } elseif ($call === 4) {
                $values[count($batch->fields) - 1] = 'new time';
            }
            return $values;
        };
        $sample = ApcPduClient::fromProvider($provider)->pdu()->getTelemetry(includeDevice: false, allowPartial: true);
        self::assertCount(4, $provider->reads);
        self::assertFalse($sample->isComplete);
        self::assertSame(ResetStatus::Changed, $sample->outletsResetStatus);
        self::assertNull($sample->outletsEnergyStartTime);
    }

    public function testExplicitEnergySelectionDoesNotCheckContinuity(): void
    {
        $provider = new FakeProvider();
        $provider->respond = static function (ReadBatch $batch, array $values, int $call) {
            foreach ($batch->fields as $i => $field) {
                if ($field->metric === O::EnergyStartTime) {
                    $values[$i] = "time$call";
                }
            }
            return $values;
        };
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        $values = $pdu->getOutletMetrics([O::Energy, O::EnergyStartTime]);
        self::assertCount(24, $values);
        self::assertCount(3, $provider->reads);
        self::assertSame('time2', $values[24]['energy_start_time']);
    }
}
