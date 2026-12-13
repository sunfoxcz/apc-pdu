<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Composer\InstalledVersions;
use InvalidArgumentException;

final class Application
{
    private const FLAGS = ['help', 'dry-run', 'live', 'allow-bulk', 'repair', 'warm'];
    private const VALUES = [
        'profile', 'layout', 'size', 'bulk-columns', 'backend', 'retries', 'max-oids', 'repair-size',
        'runs', 'pause-ms', 'call-budget', 'seconds', 'timeout',
    ];

    /** @param list<string> $args */
    public static function run(array $args): int
    {
        $options = self::options($args);
        if (isset($options['help'])) {
            self::help();
            return 0;
        }

        $live = isset($options['live']);
        if ($live && isset($options['dry-run'])) {
            throw new CliError('Choose either --live or --dry-run.');
        }
        $layout = (string) ($options['layout'] ?? 'rows');
        $profile = (string) ($options['profile'] ?? ($layout === 'baseline' ? 'snapshot' : 'telemetry'));
        $backend = (string) ($options['backend'] ?? '');
        if (
            ($live || $backend !== '')
            && !in_array($backend, ['freedsx-fresh', 'freedsx-reuse', 'native', 'binary'], true)
        ) {
            throw new CliError('Select a backend with --backend. See --help for available options.');
        }
        if ($layout === 'bulk' && $backend === 'native') {
            throw new CliError('The bulk layout requires FreeDSx or Binary.');
        }
        if ($live && $layout === 'bulk' && !isset($options['allow-bulk'])) {
            throw new CliError('GETBULK requires separate approval and the --allow-bulk flag.');
        }
        $nativeBaseline = $backend === 'native' && $layout === 'baseline';
        $warm = isset($options['warm']);
        if ($warm && !($backend === 'freedsx-reuse' || ($backend === 'native' && !$nativeBaseline))) {
            throw new CliError('Use --warm with freedsx-reuse or with Native in batch mode.');
        }

        $size = self::integer($options, 'size', 4, 1, 24);
        $bulkColumns = self::integer($options, 'bulk-columns', 4, 1, 4);
        $retries = self::integer($options, 'retries', 0, 0, 2);
        $timeout = self::integer($options, 'timeout', 1, 1, 5);
        $maxOids = self::integer($options, 'max-oids', 24, 1, 330);
        $repairSize = self::integer($options, 'repair-size', 4, 1, 24);
        $runs = self::integer($options, 'runs', 1, 1, 100);
        $pause = self::integer($options, 'pause-ms', 1000, 1, 60000);
        $budget = self::integer($options, 'call-budget', 0, 1, 100000);
        $seconds = self::integer($options, 'seconds', 0, 1, 86400);
        if (!in_array($retries, [0, 2], true)) {
            throw new CliError('Set --retries to 0 or 2.');
        }

        try {
            $plan = Plan::create($profile, $layout, $size, $bulkColumns, nativeBaseline: $nativeBaseline);
        } catch (InvalidArgumentException $e) {
            throw new CliError($e->getMessage());
        }
        $nativeBatch = $backend === 'native' && !$nativeBaseline;
        $nativePlanned = $nativeBatch ? array_sum(array_map(
            static fn (Batch $batch): int => (int) ceil(count($batch->oids) / $maxOids),
            $plan->batches,
        )) : null;
        $description = [
            'mode' => $live ? 'live' : 'dry-run',
            'pdu_row' => 1,
            'outlets' => Plan::OUTLETS,
            'profile' => $profile,
            'layout' => $layout,
            'backend' => $backend === '' ? null : $backend,
            'timeout_s' => $timeout,
            'retries' => $retries,
            'max_oids' => $nativeBatch ? $maxOids : null,
            'planned_native_get_after_max_oids' => $nativePlanned,
        ] + $plan->describe();
        if (!$live) {
            self::output($description);
            return 0;
        }
        if ($budget === 0 || $seconds === 0) {
            throw new CliError('Live runs require approved limits for --call-budget and --seconds.');
        }

        $credentials = Credentials::fromEnvironment();
        $transport = static fn (Batch $batch): Reply => throw new CliError('No transport configured.');
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $runner = new Runner(
            static function (Batch $batch) use (&$transport): Reply {
                return $transport($batch);
            },
            $budget,
            $deadline,
            str_starts_with($backend, 'freedsx') ? $retries : 0,
        );
        $baseline = $layout === 'baseline'
            ? static function (\Closure $read) use ($nativeBaseline): void {
                BaselineClient::sample($read, $nativeBaseline);
            }
            : null;

        $description['php'] = PHP_VERSION;
        $description['ext_snmp'] = phpversion('snmp') ?: null;
        $description['native_net_snmp'] = self::nativeVersion();
        $description['binary_net_snmp'] = $backend === 'binary' ? self::binaryVersion() : null;
        $hasFreeDsx = class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('freedsx/snmp');
        $description['freedsx_snmp'] = $hasFreeDsx ? InstalledVersions::getPrettyVersion('freedsx/snmp') : null;
        $description['call_budget'] = $budget;
        $description['time_budget_s'] = $seconds;
        $description['pause_ms'] = $pause;
        $description['repair'] = isset($options['repair']);
        $description['repair_size'] = $repairSize;
        $description['requested_runs'] = $runs;
        $description['warm_followup'] = $warm;
        self::output($description);

        $samples = [];
        for ($run = 1; $run <= $runs && $runner->stopReason() === null; $run++) {
            foreach ($warm ? ['cold', 'warm'] : ['cold'] as $phase) {
                if ($samples !== []) {
                    $wait = max(0, min($pause * 1_000_000, $deadline - hrtime(true)));
                    time_nanosleep(intdiv($wait, 1_000_000_000), $wait % 1_000_000_000);
                }
                if ($runner->stopReason() !== null) {
                    break;
                }
                $started = hrtime(true);
                $startedAt = Runner::utc();
                if ($phase === 'cold') {
                    $transport = match ($backend) {
                        'native' => new NativeTransport($credentials, $retries, $maxOids, $nativeBaseline, $timeout),
                        'freedsx-fresh', 'freedsx-reuse' => FreeDsxTransport::create(
                            $credentials,
                            $backend === 'freedsx-reuse',
                            $timeout,
                        ),
                        default => new BinaryTransport($credentials, $retries, $layout === 'bulk', $timeout),
                    };
                }
                try {
                    $sample = $runner->run(
                        $plan,
                        isset($options['repair']),
                        $repairSize,
                        $started,
                        $startedAt,
                        $baseline,
                    );
                } finally {
                    if ($transport instanceof BinaryTransport) {
                        $transport->close();
                    }
                }
                $sample = ['run' => $run, 'phase' => $phase] + $sample;
                self::output($sample);
                $samples[] = array_intersect_key($sample, array_flip([
                    'phase', 'duration_ms', 'sample_spread_ms', 'complete', 'php_calls',
                ]));
            }
        }

        $summary = [];
        foreach ($warm ? ['cold', 'warm'] : ['cold'] as $phase) {
            $group = array_values(array_filter(
                $samples,
                static fn (array $sample): bool => $sample['phase'] === $phase,
            ));
            $complete = array_values(array_filter($group, static fn (array $sample): bool => $sample['complete']));
            $summary[$phase] = [
                'samples_attempted' => count($group),
                'complete_samples' => count($complete),
                'php_calls' => array_sum(array_column($group, 'php_calls')),
                'all_durations_ms' => array_column($group, 'duration_ms'),
                'complete_duration_ms' => self::statistics(array_column($complete, 'duration_ms')),
                'complete_spread_ms' => self::statistics(array_column($complete, 'sample_spread_ms')),
            ];
        }
        self::output(['summary' => $summary, 'stop' => $runner->stopReason()]);
        return $summary['cold']['complete_samples'] === $runs
            && (!$warm || $summary['warm']['complete_samples'] === $runs) ? 0 : 2;
    }

    /** @param list<float> $values @return array{median: float, p95: float, max: float}|null */
    private static function statistics(array $values): ?array
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        if ($count === 0) {
            return null;
        }
        return [
            'median' => ($values[intdiv($count - 1, 2)] + $values[intdiv($count, 2)]) / 2,
            'p95' => $values[(int) ceil(0.95 * $count) - 1],
            'max' => $values[$count - 1],
        ];
    }

    private static function nativeVersion(): ?string
    {
        if (!extension_loaded('snmp')) {
            return null;
        }
        ob_start();
        phpinfo(INFO_MODULES);
        $info = (string) ob_get_clean();
        return preg_match('/^\s*NET-SNMP Version => ([\w.\-]+)\s*$/mi', $info, $match) === 1 ? $match[1] : null;
    }

    private static function binaryVersion(): ?string
    {
        $command = BinaryTransport::executable('snmpget');
        if ($command === null) {
            return null;
        }
        $process = proc_open(
            [$command, '--version'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            ['SNMPCONFPATH' => '/dev/null', 'LC_ALL' => 'C'],
        );
        if (!is_resource($process)) {
            return null;
        }
        $version = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        return preg_match('/^NET-SNMP version: ([\w.\-]+)/m', $version, $match) === 1 ? $match[1] : null;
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

    private static function help(): void
    {
        echo <<<'HELP'
APC AP8653 SNMPv3 benchmark (authPriv, SHA, AES) for NPS row 1 and 24 outlets

Run without arguments or with --dry-run to print the request plan as JSON
without contacting a PDU.

  --profile=telemetry|states|power|positions|wiring|outlets|snapshot
  --layout=rows|columns|single|probe|baseline|bulk    Defaults to rows
  --size=1..24          Outlets per batch or GETBULK max-repetitions (default 4)
  --bulk-columns=1|2|4  Columns per GETBULK request (default 4)
  --backend=freedsx-fresh|freedsx-reuse|native|binary
  --max-oids=1..330     OIDs per Native GET in batch mode (default 24)

Once the target and workload are approved, use --live with --backend,
--call-budget and --seconds. Start with --layout=probe.
Set PDU_HOST and PDU_BENCHMARK_APPROVED_HOST to the same approved IPv4 address.
Supply credentials through the PDU_SNMP_USER, PDU_SNMP_AUTH_PASS and
PDU_SNMP_PRIV_PASS environment variables. Live runs print batch records
and a summary in JSON Lines format.

  --call-budget=N  Maximum transport calls across the entire run
  --seconds=N      Time budget in seconds. A pending request may finish later.
  --runs=N         Number of samples with fresh sessions (default 1)
  --warm           Take a second sample on each new session
  --pause-ms=N     Pause between samples in milliseconds (default 1000)
  --retries=0|2    Retry count (default 0)
  --timeout=1..5   Transport timeout in seconds (default 1)
  --allow-bulk     Confirm approval for GETBULK on this run
  --repair         Fetch missing GETBULK values with targeted GET requests
  --repair-size=N  Maximum OIDs per repair GET (default 4)
  --help           Show this help

HELP;
    }
}
