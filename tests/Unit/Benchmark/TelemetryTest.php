<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Benchmark;

use Closure;
use FreeDSx\Snmp\Exception\ConnectionException;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\OidList;
use FreeDSx\Snmp\SnmpClient;
use FreeDSx\Snmp\Protocol\SnmpEncoder;
use FreeDSx\Socket\Exception\ConnectionException as SocketConnectionException;
use FreeDSx\Socket\Socket;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\Benchmark\BaselineClient;
use Sunfox\ApcPdu\Benchmark\Batch;
use Sunfox\ApcPdu\Benchmark\BinaryTransport;
use Sunfox\ApcPdu\Benchmark\DatagramQueue;
use Sunfox\ApcPdu\Benchmark\FreeDsxTransport;
use Sunfox\ApcPdu\Benchmark\Plan;
use Sunfox\ApcPdu\Benchmark\ReadStatus;
use Sunfox\ApcPdu\Benchmark\Reply;
use Sunfox\ApcPdu\Benchmark\Runner;

final class TelemetryTest extends TestCase
{
    private const PREFIX = '.1.3.6.1.4.1.318.1.1.26';
    private const WATTS = self::PREFIX . '.9.4.3.1.7';
    private const CURRENT = self::PREFIX . '.9.4.3.1.6';
    private const ENERGY = self::PREFIX . '.9.4.3.1.11';
    private const SWITCH = self::PREFIX . '.9.2.3.1.5';
    private const NUMBER = self::PREFIX . '.9.4.3.1.4';
    private const RESET = self::PREFIX . '.4.3.1.15.1';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../bin/telemetry/bootstrap.php';
    }

    public function testProfileCoverageAndMibRows(): void
    {
        foreach (array_combine(Plan::PROFILES, [24, 24, 102, 126, 150, 313, 330]) as $profile => $count) {
            $plan = Plan::create($profile, 'single', 24);
            self::assertCount($count, $plan->metrics);
            self::assertCount($count, $plan->batches[0]->oids);
        }

        $plan = Plan::create('telemetry', 'rows', 4);
        self::assertSame(
            array_map(static fn (int $field): string => self::PREFIX . ".4.3.1.{$field}.1", [5, 9, 10, 16, 17]),
            $plan->batches[0]->oids,
        );
        self::assertSame(
            [self::WATTS . '.5', self::CURRENT . '.5', self::ENERGY . '.5', self::SWITCH . '.5'],
            array_slice($plan->batches[2]->oids, 0, 4),
        );
        self::assertSame(self::RESET, $plan->batches[2]->oids[16]);

        $sharedPdu = Plan::create('positions', 'rows', 4, pdu: 2);
        self::assertSame([self::WATTS . '.29', self::CURRENT . '.29', self::ENERGY . '.29', self::SWITCH . '.29',
            self::NUMBER . '.29'], array_slice($sharedPdu->batches[2]->oids, 0, 5));
        self::assertSame(self::PREFIX . '.4.3.1.15.2', $sharedPdu->outletReset);
        self::assertSame(array_fill_keys(range(1, 24), 0.0), $this->sample($sharedPdu)['outlet_metric_spread_ms']);
    }

    public function testPlannedRowColumnAndBulkCounts(): void
    {
        foreach ([1 => 25, 3 => 9, 4 => 7, 6 => 5, 8 => 4, 12 => 3, 24 => 2] as $size => $count) {
            $plan = Plan::create('telemetry', 'rows', $size);
            self::assertCount($count, $plan->batches);
            self::assertSame(101 + $count - 1, $plan->describe()['request_varbinds']);
        }
        $columns = Plan::create('telemetry', 'columns', 4);
        self::assertSame(
            [6, 48, 49],
            array_map(static fn (Batch $batch): int => count($batch->oids), $columns->batches),
        );
        self::assertSame(self::RESET, $columns->batches[0]->oids[5]);
        self::assertSame(self::RESET, $columns->batches[2]->oids[48]);

        $bulk = Plan::create('telemetry', 'bulk', 10, 2);
        self::assertSame([self::WATTS, self::CURRENT], $bulk->batches[1]->roots);
        self::assertSame([self::WATTS . '.20', self::CURRENT . '.20'], $bulk->batches[3]->roots);
        self::assertSame(4, $bulk->batches[3]->repetitions);
        self::assertSame([self::RESET], $bulk->batches[7]->oids);
        self::assertSame(6, $bulk->describe()['planned_getbulk']);
        self::assertSame(103, $bulk->describe()['expected_response_varbinds']);
    }

    public function testActualStatusApiSubmitsTheBaselineBatches(): void
    {
        foreach ([false, true] as $native) {
            $plan = Plan::create('snapshot', 'baseline', 4, nativeBaseline: $native);
            $requests = [];
            $read = static function (Batch $batch) use ($plan, &$requests): Reply {
                $requests[] = $batch->oids;
                return self::answer($plan, $batch);
            };
            $runner = new Runner($read, 400, hrtime(true) + 10_000_000_000);
            $sample = $runner->run(
                $plan,
                false,
                4,
                hrtime(true),
                Runner::utc(),
                static function (Closure $read) use ($native): void {
                    BaselineClient::sample($read, $native);
                },
            );
            self::assertTrue($sample['complete']);
            self::assertSame($native ? 353 : 25, $sample['php_calls']);
            self::assertSame(353, $sample['requested_varbinds_at_client']);
            self::assertSame(array_map(static fn (Batch $batch): array => $batch->oids, $plan->batches), $requests);
        }
    }

    public function testReorderedBindingsUseTheSameMetricConversions(): void
    {
        $plan = Plan::create('telemetry', 'single', 24);
        $reply = self::answer($plan, $plan->batches[0], [
            self::PREFIX . '.4.3.1.5.1' => 'INTEGER: 58',
            self::PREFIX . '.4.3.1.9.1' => '-1',
            self::PREFIX . '.4.3.1.16.1' => '60',
            self::PREFIX . '.4.3.1.17.1' => '96',
            self::WATTS . '.24' => '0',
            self::CURRENT . '.24' => '7',
            self::ENERGY . '.24' => '123',
            self::SWITCH . '.24' => 'off(1)',
        ]);
        $sample = $this->sample($plan, static fn (Batch $batch): Reply => $reply);
        self::assertTrue($sample['complete']);
        self::assertSame('single-observation', $sample['outlet_reset']);
        self::assertSame(580.0, $sample['measurements'][self::PREFIX . '.4.3.1.5.1']['value']);
        self::assertSame(600.0, $sample['measurements'][self::PREFIX . '.4.3.1.16.1']['value']);
        self::assertSame(0.96, $sample['measurements'][self::PREFIX . '.4.3.1.17.1']['value']);
        self::assertSame(-1.0, $sample['measurements'][self::PREFIX . '.4.3.1.9.1']['value']);
        self::assertSame([self::PREFIX . '.4.3.1.9.1'], $sample['unavailable_oids']);
        self::assertSame(0.0, $sample['measurements'][self::WATTS . '.24']['value']);
        self::assertSame(0.7, $sample['measurements'][self::CURRENT . '.24']['value']);
        self::assertSame(12.3, $sample['measurements'][self::ENERGY . '.24']['value']);
        self::assertSame(1, $sample['measurements'][self::SWITCH . '.24']['value']);
        self::assertStringNotContainsString('synthetic label', json_encode($sample, JSON_THROW_ON_ERROR));
    }

    public function testDuplicateMissingForeignAndWrongReportedNumber(): void
    {
        $plan = Plan::create('positions', 'single', 24);
        $reply = self::answer($plan, $plan->batches[0], [self::NUMBER . '.12' => '13']);
        $bindings = array_values(array_filter(
            $reply->bindings,
            static fn (array $binding): bool => $binding[0] !== self::ENERGY . '.17',
        ));
        $bindings[] = [self::WATTS . '.29', '17'];
        $bindings[] = [self::SWITCH . '.21', '1'];

        $sample = $this->sample($plan, static fn (Batch $batch): Reply => new Reply(ReadStatus::Ok, $bindings));
        self::assertFalse($sample['complete']);
        self::assertEqualsCanonicalizing(
            [self::ENERGY . '.17', self::NUMBER . '.12', self::SWITCH . '.21'],
            $sample['missing_oids'],
        );
        self::assertContains('unexpected:' . self::WATTS . '.29', $sample['anomalies']);
        self::assertArrayNotHasKey(self::SWITCH . '.21', $sample['measurements']);
    }

    public function testShortBulkRepairsOnlyItsMissingOidsAndKeepsOriginalCoverage(): void
    {
        $plan = Plan::create('power', 'bulk', 24, 1);
        $repaired = [];
        $sample = $this->sample(
            $plan,
            static function (Batch $batch) use ($plan, &$repaired): Reply {
                if ($batch->roots !== []) {
                    $bindings = self::answer($plan, $batch)->bindings;
                    return new Reply(ReadStatus::Ok, array_slice($bindings, 0, 22));
                }
                array_push($repaired, ...$batch->oids);
                return self::answer($plan, $batch);
            },
            repair: true,
        );
        self::assertSame([self::WATTS . '.1', self::WATTS . '.2'], $repaired);
        self::assertSame($repaired, $sample['primary_missing_oids']);
        self::assertTrue($sample['complete']);
        self::assertSame(1, $sample['get_calls']);
        self::assertSame(1, $sample['getbulk_calls']);
    }

    public function testBulkEndOfMibViewAndColumnTransitionDoNotCountAsCoverage(): void
    {
        $plan = Plan::create('power', 'bulk', 24, 1);
        $sample = $this->sample($plan, static fn (Batch $batch): Reply => new Reply(ReadStatus::Ok, [
            [self::WATTS . '.1', '17'], [self::WATTS . '.2', null], [self::ENERGY . '.1', '9999'],
        ]));
        self::assertCount(23, $sample['missing_oids']);
        self::assertFalse($sample['complete']);
        self::assertContains('exception:' . self::WATTS . '.2', $sample['anomalies']);
        self::assertContains('unexpected:' . self::ENERGY . '.1', $sample['anomalies']);
    }

    public function testTooBigSplitsOnlyTheFailedGetAndStopsFurtherLargeRequests(): void
    {
        $plan = Plan::create('telemetry', 'rows', 8);
        $requests = [];
        $sample = $this->sample($plan, static function (Batch $batch) use ($plan, &$requests): Reply {
            $requests[] = $batch->oids;
            return count($batch->oids) > 20 ? new Reply(ReadStatus::TooBig) : self::answer($plan, $batch);
        });
        self::assertSame([5, 33, 17, 16], array_map('count', $requests));
        self::assertSame($requests[1], array_merge($requests[2], $requests[3]));
        self::assertSame('tooBig', $sample['stop']);
        self::assertCount(64, $sample['missing_oids']);
    }

    public function testOneFailedBatchDoesNotRepeatOtherBatchesAndStillChecksReset(): void
    {
        $plan = Plan::create('telemetry', 'rows', 8);
        $requests = [];
        $sample = $this->sample($plan, static function (Batch $batch) use ($plan, &$requests): Reply {
            $requests[] = $batch->oids;
            if (count($requests) === 3) {
                return new Reply(ReadStatus::Connection);
            }
            return self::answer($plan, $batch, [self::RESET => count($requests) < 3 ? 'first' : 'second']);
        });
        self::assertSame(array_map(static fn (Batch $batch): array => $batch->oids, $plan->batches), $requests);
        self::assertSame(32, count($sample['missing_oids']));
        self::assertSame('changed', $sample['outlet_reset']);
        self::assertFalse($sample['complete']);
        self::assertArrayHasKey(self::WATTS . '.24', $sample['measurements']);
    }

    public function testAuthenticationAndRepeatedConnectionFailuresStopTheSeries(): void
    {
        $plan = Plan::create('telemetry', 'rows', 4);
        foreach ([ReadStatus::Security, ReadStatus::Connection] as $status) {
            $sample = $this->sample($plan, static fn (Batch $batch): Reply => new Reply($status));
            self::assertSame($status->value, $sample['stop']);
            self::assertSame($status === ReadStatus::Security ? 1 : 2, $sample['php_calls']);
            self::assertFalse($sample['complete']);
        }
    }

    public function testUnchangedRepeatedResetAndDifferentDeviceReset(): void
    {
        $plan = Plan::create('telemetry', 'columns', 4);
        $sample = $this->sample($plan, static fn (Batch $batch): Reply => self::answer($plan, $batch, [
            self::PREFIX . '.4.3.1.10.1' => 'device-reset',
            self::RESET => 'outlet-reset',
        ]));
        self::assertTrue($sample['complete']);
        self::assertSame('consistent', $sample['outlet_reset']);
        self::assertStringNotContainsString('outlet-reset', json_encode($sample, JSON_THROW_ON_ERROR));
    }

    public function testFreeDsxReopensAfterConnectionLossAndRetriesOnlyThatBatch(): void
    {
        $plan = Plan::create('power', 'probe', 4);
        $first = $this->createMock(SnmpClient::class);
        $second = $this->createMock(SnmpClient::class);
        $first->expects(self::exactly(2))->method('get')->willReturnCallback(static function (string $oid): OidList {
            if ($oid === self::WATTS . '.12') {
                throw new ConnectionException('synthetic timeout');
            }
            return new OidList(Oid::fromInteger($oid, 1));
        });
        $first->expects(self::once())->method('close');
        $second->expects(self::exactly(2))->method('get')
            ->willReturnCallback(static fn (string $oid): OidList => new OidList(Oid::fromInteger($oid, 2)));
        $sessions = [[$first, null], [$second, null]];
        $client = new FreeDsxTransport(static function () use (&$sessions): array {
            return array_shift($sessions) ?? throw new \LogicException('Unexpected client');
        }, true);
        $runner = new Runner(Closure::fromCallable($client), 10, hrtime(true) + 10_000_000_000, 2);
        $sample = $runner->run($plan, false, 4, hrtime(true), Runner::utc());
        self::assertTrue($sample['complete']);
        self::assertSame(1, $sample['application_connection_retries']);
        self::assertSame(4, $sample['php_calls']);
        self::assertSame([], $sessions);
    }

    public function testFreeDsxDoesNotWaitForAnotherDatagramWhenTheFirstIsIncomplete(): void
    {
        $socket = $this->createMock(Socket::class);
        $socket->expects(self::once())->method('read')->willReturn("\x30\x20\x02\x01\x03");
        $queue = new DatagramQueue($socket, new SnmpEncoder());

        $this->expectException(SocketConnectionException::class);
        $queue->getMessage();
    }

    public function testBinaryOutputKeepsDuplicatesAndDistinguishesSnmpExceptionsFromStrings(): void
    {
        $reply = BinaryTransport::parse(
            ".1.2.3 = Hex-STRING: 4E 6F 20\n 53 75 63 68 20 4F 62 6A 65 63 74\n"
            . ".1.2.3 = INTEGER: 0\n.1.2.4 = No Such Object available on this agent at this OID\n",
        );
        self::assertSame(ReadStatus::Ok, $reply->status);
        self::assertSame([['.1.2.3', 'No Such Object'], ['.1.2.3', 'INTEGER: 0'], ['.1.2.4', null]], $reply->bindings);
    }

    public function testDryRunWorksWithNoCredentialsOrNetworkingFunctions(): void
    {
        $script = __DIR__ . '/../../../bin/benchmark-telemetry';
        $disabled = 'stream_socket_client,socket_create,fsockopen,snmp3_get,proc_open,exec,shell_exec,system,passthru';
        $child = proc_open(
            [PHP_BINARY, '-d', "disable_functions={$disabled}", $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            [],
        );
        self::assertIsResource($child);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($child), $output);
        $plan = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('dry-run', $plan['mode']);
        self::assertSame(7, $plan['planned_get']);
        self::assertSame(102, $plan['unique_oids']);
        self::assertSame(1, $plan['timeout_s']);
    }

    public function testDryRunAcceptsLongerTimeoutIndependentlyOfRetries(): void
    {
        $script = __DIR__ . '/../../../bin/benchmark-telemetry';
        $child = proc_open(
            [PHP_BINARY, $script, '--dry-run', '--timeout=3', '--retries=0', '--backend=native'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            [],
        );
        self::assertIsResource($child);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($child), $output);
        $plan = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3, $plan['timeout_s']);
        self::assertSame(0, $plan['retries']);
        self::assertSame(7, $plan['planned_get']);
        self::assertSame('usm-privacy', ReadStatus::securityDetail('snmpget: Decryption error'));
        self::assertSame('usm-time-window', ReadStatus::securityDetail('not in time window'));
    }

    /** @param (Closure(Batch): Reply)|null $read @return array<string, mixed> */
    private function sample(Plan $plan, ?Closure $read = null, bool $repair = false): array
    {
        $runner = new Runner(
            $read ?? static fn (Batch $batch): Reply => self::answer($plan, $batch),
            400,
            hrtime(true) + 10_000_000_000,
        );
        return $runner->run($plan, $repair, 4, hrtime(true), Runner::utc());
    }

    /** @param array<string, string> $overrides */
    private static function answer(Plan $plan, Batch $batch, array $overrides = []): Reply
    {
        $bindings = [];
        foreach (array_reverse($batch->oids) as $oid) {
            [$metric, $number] = $plan->metrics[$oid];
            $raw = $overrides[$oid] ?? match (true) {
                str_starts_with($oid, self::NUMBER . '.') => (string) $number,
                $metric->isString() => 'synthetic label',
                default => '2',
            };
            $bindings[] = [$oid, $raw];
        }
        return new Reply(ReadStatus::Ok, $bindings, dataRequests: 1);
    }
}
