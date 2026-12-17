<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Console;

use Nette\CommandLine\ColorDepth;
use Nette\CommandLine\Console;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\AuthenticationException;
use Sunfox\ApcPdu\Console\Application;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;
use Sunfox\ApcPdu\Tests\Unit\FakeProvider;
use Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp\SimulatedTransport;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\WriteRejectedException;

final class ApplicationTest extends TestCase
{
    private FakeProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new FakeProvider(6);
    }

    public function testOfflineHelpAndVersion(): void
    {
        [$code, $help, $error] = $this->runCli([]);
        self::assertSame(0, $code);
        self::assertSame('', $error);
        self::assertStringContainsString('PDU_SNMP_AUTH_PASS', $help);
        self::assertStringContainsString('telemetry', $help);
        self::assertStringNotContainsString("\e[", $help);
        self::assertSame($help, $this->runCli(['--no-color', '-h'], ColorDepth::Ansi16)[1]);
        self::assertStringContainsString('APC PDU ', $this->runCli(['--version'])[1]);
        self::assertStringContainsString('apparent_power', $this->runCli(['metrics', '--help'])[1]);
        self::assertStringContainsString('current', $this->runCli(['outlet-metrics', '--help'])[1]);
        self::assertSame([], $this->provider->reads);
    }

    #[TestWith(['unknown'])]
    #[TestWith(['status', '--pdu=0'])]
    #[TestWith(['--pdu', '5', 'identity'])]
    #[TestWith(['outlet'])]
    #[TestWith(['outlet', '0'])]
    #[TestWith(['telemetry', '2', 'bad'])]
    #[TestWith(['metrics'])]
    #[TestWith(['metrics', 'current'])]
    #[TestWith(['outlet-metrics', '2', 'load_status'])]
    #[TestWith(['status', '--allow-partial'])]
    public function testInvalidInputBeforeRead(string ...$arguments): void
    {
        [$code, $text, $error] = $this->runCli($arguments);
        self::assertSame(2, $code);
        self::assertSame('', $text);
        self::assertStringContainsString('Usage:', $error);
        self::assertSame([], $this->provider->reads);
    }

    #[TestWith(['identity', '/modelNumber +time/'])]
    #[TestWith(['capabilities', '/switchedOutletCount +6/'])]
    #[TestWith(['status', '/loadStatus +Normal/'])]
    #[TestWith(['inventory', '/^ +6 +time +1 +1 +1 +"" +time/m'])]
    #[TestWith(['snapshot', '/^ +6 +Off +0 +0 +0 +0 +""/m'])]
    #[TestWith(['telemetry', '/^ +6 +Off +0 +0 +0$/m'])]
    public function testReadProfile(string $command, string $pattern): void
    {
        [$code, $text, $error] = $this->runCli(['--pdu=2', $command]);
        self::assertSame(0, $code);
        self::assertSame('', $error);
        self::assertMatchesRegularExpression($pattern, $text);
        foreach ($this->provider->reads as $batch) {
            self::assertSame(2, $batch->pduIndex);
        }
    }

    public function testOutletUsesLocalNumberAndKeepsMissingStateDistinctFromOff(): void
    {
        $this->provider->respond = static function (ReadBatch $batch, array $values): array {
            foreach ($batch->fields as $key => $field) {
                if ($field->metric === OutletMetric::State) {
                    $values[$key] = null;
                } elseif ($field->metric === OutletMetric::Name) {
                    $values[$key] = "Server\nA\e[31m";
                }
            }
            return $values;
        };
        [$code, $text] = $this->runCli(['outlet', '5', '--pdu', '2']);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/rowIndex +11/', $text);
        self::assertMatchesRegularExpression('/state +unavailable/', $text);
        self::assertMatchesRegularExpression('/name +Server A/', $text);
        self::assertStringNotContainsString("\e", $text);
    }

    public function testMetricSelections(): void
    {
        [$code, $text] = $this->runCli(['metrics', 'power', 'energy']);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/power +0 W\nenergy +0 kWh/', $text);
        self::assertCount(1, $this->provider->reads);
        self::assertCount(2, $this->provider->reads[0]->fields);
        [$code, $text] = $this->runCli(['outlet-metrics', '2', 'current', 'state']);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/current +0 A\nstate +Off/', $text);
    }

    public function testPartialTelemetryReportsFailedMeasurementAndResetStatus(): void
    {
        $this->provider->respond = static function (ReadBatch $batch, array $values): array {
            foreach ($batch->fields as $key => $field) {
                if ($field->metric === OutletMetric::Current && $field->outletNumber === 6) {
                    unset($values[$key]);
                }
            }
            return $values;
        };
        [$code, $text, $error] = $this->runCli(['telemetry', '2', '6', '--allow-partial']);
        self::assertSame(1, $code);
        self::assertMatchesRegularExpression('/Complete +no/', $text);
        self::assertMatchesRegularExpression('/Outlet reset status +Consistent/', $text);
        self::assertMatchesRegularExpression('/^ +6 +Off +0 +unavailable +0$/m', $text);
        self::assertSame(2, substr_count($text, 'Off'));
        self::assertStringContainsString('current on outlet 6', $error);
        [$code, $text] = $this->runCli(['telemetry', '2', '6']);
        self::assertSame(1, $code);
        self::assertSame('', $text);
    }

    public function testFailureDoesNotExposeCredentials(): void
    {
        $this->provider->respond = static fn() => throw new AuthenticationException('private-credential');
        [$code, $text, $error] = $this->runCli(['status']);
        self::assertSame(1, $code);
        self::assertSame('', $text);
        self::assertStringContainsString('AuthenticationException', $error);
        self::assertStringNotContainsString('private-credential', $error);
    }

    #[TestWith([['on', '5'], '9.2.4.1.5.29', 1])]
    #[TestWith([['off', '5'], '9.2.4.1.5.29', 2])]
    #[TestWith([['reboot', '5'], '9.2.4.1.5.29', 3])]
    #[TestWith([['set-name', '5', 'Server A'], '9.4.1.1.3.29', 'Server A'])]
    #[TestWith([['set-link', '5', 'https://example.org'], '9.4.1.1.8.29', 'https://example.org'])]
    #[TestWith([['set-threshold', '5', 'low', '0'], '9.4.1.1.5.29', 0])]
    #[TestWith([['set-threshold', '5', 'near-overload', '90'], '9.4.1.1.6.29', 90])]
    #[TestWith([['set-threshold', '5', 'overload', '100'], '9.4.1.1.7.29', 100])]
    #[TestWith([['reset', 'device', 'energy'], '4.1.1.11.2', 2])]
    #[TestWith([['reset', 'device', 'peak-power'], '4.1.1.10.2', 2])]
    #[TestWith([['reset', 'outlets', 'energy'], '4.1.1.12.2', 2])]
    #[TestWith([['reset', 'outlets', 'peak-power'], '4.1.1.13.2', 2])]
    public function testWriteOnSelectedRow(array $args, string $oid, string|int $value): void
    {
        $transport = new SimulatedTransport();
        [$code, $out, $err] = $this->runCli([...$args, '--pdu=2', '--yes'], transport: $transport);
        self::assertSame(0, $code);
        self::assertSame('', $err);
        self::assertStringContainsString('SET confirmed for PDU 2', $out);
        self::assertSame([[$oid, $value]], $transport->writes);
        self::assertSame($args[0] === 'reset' ? [] : [3, 3], $transport->sizes());
    }

    #[TestWith(['on', '1'])]
    #[TestWith(['reset', 'outlets', 'energy'])]
    #[TestWith(['reboot', '0', '--yes'])]
    #[TestWith(['off', '1', '2', '--yes'])]
    #[TestWith(['set-name', '1', '--yes'])]
    #[TestWith(['set-threshold', '1', 'low', '-1', '--yes'])]
    #[TestWith(['set-threshold', '1', 'overload', '1.1', '--yes'])]
    #[TestWith(['set-threshold', '1', 'high', '5', '--yes'])]
    #[TestWith(['reset', 'outlet', 'energy', '--yes'])]
    #[TestWith(['reset', 'device', 'unknown', '--yes'])]
    public function testInvalidOrUnconfirmedCommandDoesNotContactDevice(string ...$args): void
    {
        $transport = new SimulatedTransport();
        [$code, $out, $err] = $this->runCli($args, transport: $transport);
        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('Usage:', $err);
        self::assertSame([], $transport->calls);
        self::assertSame([], $transport->writes);
    }

    #[TestWith(['4.2.1.4.1'])]
    #[TestWith(['4.2.1.5.1'])]
    #[TestWith(['4.2.1.6.1'])]
    public function testMixedNpsGroupBlocksOutletWrite(string $column): void
    {
        $transport = new SimulatedTransport();
        $transport->overrides[$column] = 12;
        [$code, , $err] = $this->runCli(['on', '5', '--pdu=2', '-y'], transport: $transport);
        self::assertSame(1, $code);
        self::assertStringContainsString('Cannot verify matching', $err);
        self::assertSame([], $transport->writes);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWriteFailuresNeverRetry(bool $rejected): void
    {
        $transport = new SimulatedTransport();
        $transport->failure = $rejected ? new WriteRejectedException('private') : new TimeoutException('private');
        [$code, $out, $err] = $this->runCli(['reboot', '5', '-y'], transport: $transport);
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString($rejected ? 'WriteRejectedException' : 'before retrying', $err);
        self::assertStringNotContainsString('private', $err);
        self::assertSame([['9.2.4.1.5.5', 3]], $transport->writes);
    }

    /** @return array{int, string, string} */
    private function runCli(
        array $arguments,
        ColorDepth $depth = ColorDepth::None,
        ?SimulatedTransport $transport = null,
    ): array {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $provider = $transport === null
            ? $this->provider
            : new SnmpProvider('test.invalid', $transport, new ReadOptions());
        $app = new Application(
            new Console($out, $depth),
            new Console($err, $depth),
            ApcPduClient::fromProvider($provider),
        );
        $code = $app->run($arguments);
        return [$code, stream_get_contents($out, offset: 0), stream_get_contents($err, offset: 0)];
    }
}
