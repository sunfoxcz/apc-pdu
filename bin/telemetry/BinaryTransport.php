<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

final class BinaryTransport
{
    private readonly string $directory;

    public function __construct(
        Credentials $credentials,
        private readonly int $retries,
        bool $bulk,
        private readonly int $timeoutSeconds = 1,
    ) {
        foreach ([$credentials->user, $credentials->auth, $credentials->priv] as $token) {
            if (preg_match('/^[!-~]+$/D', $token) !== 1 || strpbrk($token, "#\"'\\") !== false) {
                throw new CliError('Skipping Binary because the credentials cannot be safely encoded for Net-SNMP.');
            }
        }
        foreach ($bulk ? ['snmpget', 'snmpbulkget'] : ['snmpget'] as $command) {
            if (self::executable($command) === null) {
                throw new CliError('The Binary backend requires the Net-SNMP command-line tools.');
            }
        }
        $this->directory = sys_get_temp_dir() . '/pdu-benchmark-' . bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700)) {
            throw new CliError('Could not create the private Net-SNMP configuration directory.');
        }
        register_shutdown_function($this->close(...));
        if (!mkdir($this->directory . '/cert_indexes', 0700)) {
            throw new CliError('Could not create the private Net-SNMP cert_indexes directory.');
        }
        $config = $this->directory . '/snmp.conf';
        $mask = umask(0077);
        try {
            $data = "defSecurityName {$credentials->user}\n"
                . "defAuthPassphrase {$credentials->auth}\ndefPrivPassphrase {$credentials->priv}\n"
                . "alias benchmark-target udp:{$credentials->address}:161\n";
            if (file_put_contents($config, $data, LOCK_EX) !== strlen($data)) {
                throw new CliError('Could not save the private Net-SNMP configuration file.');
            }
        } finally {
            umask($mask);
        }
    }

    public function close(): void
    {
        if (is_dir($this->directory)) {
            @unlink($this->directory . '/snmp.conf');
            @rmdir($this->directory . '/cert_indexes');
            @rmdir($this->directory);
        }
    }

    public function __invoke(Batch $batch): Reply
    {
        $bulk = $batch->roots !== [];
        $executable = self::executable($bulk ? 'snmpbulkget' : 'snmpget');
        if ($executable === null) {
            return new Reply(ReadStatus::Error);
        }
        $command = [
            $executable, '-v3', '-l', 'authPriv', '-a', 'SHA', '-x', 'AES', '-r',
            (string) $this->retries, '-t', (string) $this->timeoutSeconds, '-On', '-Oe', '-Ot', '-Ox', '-Ih',
        ];
        if ($bulk) {
            array_push($command, '-Cn0', '-Cr' . $batch->repetitions);
        } else {
            $command[] = '-Cf'; // Keep one explicit GET on errors.
        }
        $command[] = 'alias:benchmark-target';
        array_push($command, ...($batch->roots ?: $batch->oids));
        $environment = [
            'SNMPCONFPATH' => $this->directory, 'SNMP_PERSISTENT_DIR' => $this->directory, 'LC_ALL' => 'C',
            'MIBS' => '', 'HOME' => $this->directory,
        ];
        // Keep diagnostics separate from bindings and never print either raw stream.
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        if (!is_resource($process)) {
            return new Reply(ReadStatus::Error);
        }
        $streams = [1 => $pipes[1], 2 => $pipes[2]];
        $buffers = [1 => '', 2 => ''];
        foreach ($streams as $stream) {
            stream_set_blocking($stream, false);
        }
        while ($streams !== []) {
            $ready = $streams;
            $write = $except = null;
            if (stream_select($ready, $write, $except, null) === false) {
                foreach ($streams as $stream) {
                    fclose($stream);
                }
                proc_terminate($process);
                proc_close($process);
                return new Reply(ReadStatus::Error);
            }
            foreach ($ready as $number => $stream) {
                $buffers[$number] .= (string) fread($stream, 8192);
                if (feof($stream)) {
                    fclose($stream);
                    unset($streams[$number]);
                }
            }
        }
        $exit = proc_close($process);
        if ($exit === 0) {
            return self::parse($buffers[1]);
        }
        $status = ReadStatus::fromDiagnostic($buffers[2]);
        $anomalies = $status === ReadStatus::Security
            ? [ReadStatus::securityDetail($buffers[2])]
            : [];
        return new Reply($status, anomalies: $anomalies);
    }

    public static function parse(string $output): Reply
    {
        $bindings = $hex = [];
        foreach (explode("\n", rtrim($output, "\r\n")) as $line) {
            if (preg_match('/^(\.\d+(?:\.\d+)+) = (.*)$/D', $line, $match) === 1) {
                [, $oid, $raw] = $match;
                $exception = preg_match('/^(?:No Such (?:Object|Instance)|No more variables|End of MIB)/i', $raw);
                $bindings[] = [$oid, $exception === 1 ? null : $raw];
                if (str_starts_with($raw, 'Hex-STRING:')) {
                    $hex[count($bindings) - 1] = substr($raw, 11);
                }
            } elseif (isset($hex[count($bindings) - 1]) && preg_match('/^\s*(?:[0-9a-f]{2}\s*)+$/iD', $line) === 1) {
                $hex[count($bindings) - 1] .= $line;
            } elseif (trim($line) !== '') {
                return new Reply(ReadStatus::Error);
            }
        }
        foreach ($hex as $index => $raw) {
            $bytes = preg_replace('/\s+/', '', $raw) ?? '';
            if (preg_match('/^(?:[0-9a-f]{2})*$/iD', $bytes) !== 1) {
                return new Reply(ReadStatus::Error);
            }
            $value = hex2bin($bytes);
            $bindings[$index][1] = $value === false ? null : $value;
        }
        return new Reply(ReadStatus::Ok, $bindings);
    }

    public static function executable(string $name): ?string
    {
        foreach (['/usr/bin/', '/usr/local/bin/', '/bin/'] as $prefix) {
            if (is_executable($prefix . $name)) {
                return $prefix . $name;
            }
        }
        return null;
    }
}
