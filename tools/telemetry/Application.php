<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\Dto\PduTelemetry;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\FreeDsxTransport;
use Sunfox\ApcPdu\Protocol\Snmp\NativeTransport;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;
use Sunfox\ApcPdu\SnmpBackend;

final class Application
{
    private const FLAGS = ['help', 'dry-run', 'live', 'allow-bulk', 'warm'];
    private const VALUES = ['profile', 'backend', 'retries', 'runs', 'pause-ms', 'call-budget', 'seconds', 'timeout'];

    public static function run(array $args): int
    {
        $options = self::options($args);
        if (isset($options['help'])) {
            echo <<<'HELP'
AP8653 SNMPv3 benchmark using production profiles, SHA/AES and NPS row 1.
The default dry run simulates 24 outlets without credentials or network access.
  --dry-run | --live   Live runs require an approved host, backend, call budget and seconds.
  --backend=freedsx|native
  --profile=telemetry|inventory|snapshot|identity|states|power|wiring|positions|probe
  --allow-bulk         Required for live FreeDSx telemetry.
  --call-budget=N      Maximum adapter calls across all runs, including capability discovery.
  --seconds=N          Total time budget. A pending request may finish later.
  --timeout=1..5       Seconds per attempt (default 3).
  --retries=0..3       Read retries per failed batch (default 0).
  --runs=1..100        Fresh sessions (default 1).
  --warm               Also sample the same instance a second time.
  --pause-ms=N         Pause between live samples (default 1000).

HELP;
            return 0;
        }
        $live = isset($options['live']);
        if ($live && isset($options['dry-run'])) {
            throw new CliError('Choose either --live or --dry-run.');
        }
        if ($live && !isset($options['backend'], $options['call-budget'], $options['seconds'])) {
            throw new CliError('Live runs require --backend, --call-budget and --seconds.');
        }
        $backend = match ($options['backend'] ?? 'freedsx') {
            'freedsx' => SnmpBackend::FreeDsx,
            'native' => SnmpBackend::Native,
            default => throw new CliError('Unknown backend.'),
        };
        $profile = $options['profile'] ?? 'telemetry';
        $bulk = $backend === SnmpBackend::FreeDsx && $profile === 'telemetry';
        if ($live && $bulk && !isset($options['allow-bulk'])) {
            throw new CliError('GETBULK requires separate approval and --allow-bulk.');
        }
        $timeout = self::integer($options, 'timeout', 3, 1, 5) * 1_000_000;
        $settings = new ReadOptions($timeout, self::integer($options, 'retries', 0, 0, 3), $bulk ? 12 : 0);
        $runs = self::integer($options, 'runs', 1, 1, 100);
        $pause = self::integer($options, 'pause-ms', 1000, 0, 60000);
        $remaining = self::integer($options, 'call-budget', 10000, 1, 10000);
        $deadline = hrtime(true) + self::integer($options, 'seconds', 60, 1, 3600) * 1e9;
        $complete = true;
        for ($run = 1; $run <= $runs; $run++) {
            $provider = $live ? self::provider($backend, $settings) : null;
            $probe = new Probe($provider, $settings, $remaining, $deadline);
            $pdu = ApcPduClient::fromProvider($probe)->pdu();
            foreach (isset($options['warm']) ? [false, true] : [false] as $warm) {
                if ($live && ($run > 1 || $warm)) {
                    usleep($pause * 1000);
                }
                $probe->calls = $probe->unique = [];
                $start = hrtime(true);
                $budget = max(1, (int) (($deadline - $start) / 1e6));
                $error = $result = null;
                try {
                    $result = match ($profile) {
                        'telemetry' => $pdu->getTelemetry(allowPartial: true, timeBudgetMs: $budget),
                        'inventory' => $pdu->getInventory($budget),
                        'snapshot' => $pdu->getSnapshot($budget),
                        'identity' => $pdu->getIdentity(),
                        'states' => $pdu->getOutletMetrics([OutletMetric::State], timeBudgetMs: $budget),
                        'power' => $pdu->getOutletMetrics([OutletMetric::Power], timeBudgetMs: $budget),
                        'wiring' => $pdu->getOutletMetrics([OutletMetric::Name, OutletMetric::ReportedNumber], [2, 6]),
                        'positions' => $pdu->getTelemetry([2, 6], false, timeBudgetMs: $budget),
                        'probe' => $pdu->getPower(),
                        default => throw new CliError('Unknown profile.'),
                    };
                } catch (PduException $failure) {
                    $error = $failure::class;
                }
                $remaining -= count($probe->calls);
                $sample = $result instanceof PduTelemetry ? $result : null;
                $times = [];
                foreach ($sample?->batches ?? [] as $batch) {
                    foreach ($batch->accepted as $field) {
                        if ($field->metric === OutletMetric::Power || $field->metric === DeviceMetric::Power) {
                            $times[] = (float) $batch->measuredAt->format('U.u');
                        }
                    }
                }
                $ok = $error === null && ($sample?->isComplete ?? true);
                self::output([
                    'mode' => $live ? 'live' : 'simulation', 'backend' => $backend->name, 'profile' => $profile,
                    'run' => $run, 'warm' => $warm, 'complete' => $ok, 'failure' => $error,
                    'durationMs' => (hrtime(true) - $start) / 1e6, 'adapterCalls' => count($probe->calls),
                    'uniqueRequested' => count($probe->unique), 'batches' => $probe->calls,
                    'spreadMs' => $times ? (max($times) - min($times)) * 1000 : null,
                    'reset' => $sample?->outletsResetStatus->name,
                    'errors' => array_map(static fn($e) => $e->cause::class, $sample?->errors ?? []),
                ]);
                $complete = $complete && $ok;
                if ($error !== null) {
                    return 1;
                }
            }
        }
        return $complete ? 0 : 1;
    }

    private static function provider(SnmpBackend $backend, ReadOptions $options): SnmpProvider
    {
        $credentials = Credentials::fromEnvironment($backend);
        $host = $credentials->address;
        $security = $credentials->security;
        $transport = $backend === SnmpBackend::FreeDsx
            ? new FreeDsxTransport($host, $security, $options->timeoutMicros)
            : new NativeTransport($host, $security, $options->timeoutMicros);
        return new SnmpProvider($host, $transport, $options);
    }

    /** @param list<string> $args @return array<string, string|true> */
    private static function options(array $args): array
    {
        $options = [];
        foreach ($args as $argument) {
            if (preg_match('/^--([a-z-]+)(?:=(.*))?$/D', $argument, $parts) !== 1) {
                throw new CliError('Use --option or --option=value.');
            }
            $name = $parts[1];
            if (isset($options[$name])) {
                throw new CliError('Specify each option only once.');
            }
            if (in_array($name, self::FLAGS, true) && !isset($parts[2])) {
                $options[$name] = true;
            } elseif (in_array($name, self::VALUES, true) && isset($parts[2]) && $parts[2] !== '') {
                $options[$name] = $parts[2];
            } else {
                throw new CliError('Unknown option or missing value. See --help.');
            }
        }
        return $options;
    }

    /** @param array<string, string|true> $options */
    private static function integer(array $options, string $key, int $default, int $min, int $max): int
    {
        if (!isset($options[$key])) {
            return $default;
        }
        $value = filter_var($options[$key], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($value === false) {
            throw new CliError("--{$key} requires an integer from {$min} to {$max}.");
        }
        return $value;
    }

    /** @param array<string, mixed> $record */
    private static function output(array $record): void
    {
        echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
    }
}
