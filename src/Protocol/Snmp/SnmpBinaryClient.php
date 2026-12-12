<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\SnmpBinaryNotFoundException;

/**
 * SNMP client using the snmpget binary for all operations.
 *
 * This client provides efficient batch operations using a single shell command
 * for multiple OIDs, but requires the net-snmp package to be installed.
 */
final class SnmpBinaryClient implements SnmpWritableClientInterface
{
    public function __construct(
        private string $host,
        private int $timeout = 1000000,
        private int $retries = 3,
    ) {
    }

    public static function isAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        exec('command -v snmpget 2>/dev/null', $output, $status);
        return $status === 0;
    }

    public function getV1(string $oid, string $community): string
    {
        $result = $this->getV1Batch([$oid], $community);

        return $result[$oid];
    }

    /**
     * @inheritDoc
     */
    public function getV1Batch(array $oids, string $community): array
    {
        if ($oids === []) {
            return [];
        }

        $timeoutSeconds = (int) ceil($this->timeout / 1000000);
        $oidsEscaped = array_map('escapeshellarg', $oids);

        $cmd = sprintf(
            'snmpget -v1 -c %s -t %d -r %d -Oqve %s %s 2>&1',
            escapeshellarg($community),
            $timeoutSeconds,
            $this->retries,
            escapeshellarg($this->host),
            implode(' ', $oidsEscaped),
        );

        $output = $this->executeCommand($cmd);

        return $this->parseBatchOutput($oids, $output);
    }

    public function getV3(
        string $oid,
        string $username,
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): string {
        $result = $this->getV3Batch(
            [$oid],
            $username,
            $securityLevel,
            $authProtocol,
            $authPassphrase,
            $privProtocol,
            $privPassphrase,
        );

        return $result[$oid];
    }

    /**
     * @inheritDoc
     */
    public function getV3Batch(
        array $oids,
        string $username,
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): array {
        if ($oids === []) {
            return [];
        }

        $timeoutSeconds = (int) ceil($this->timeout / 1000000);
        $oidsEscaped = array_map('escapeshellarg', $oids);

        $cmd = sprintf(
            'snmpget -v3 -l %s -u %s %s -t %d -r %d -Oqve %s %s 2>&1',
            escapeshellarg($securityLevel),
            escapeshellarg($username),
            $this->securityOptions($securityLevel, $authProtocol, $authPassphrase, $privProtocol, $privPassphrase),
            $timeoutSeconds,
            $this->retries,
            escapeshellarg($this->host),
            implode(' ', $oidsEscaped),
        );

        $output = $this->executeCommand($cmd);

        return $this->parseBatchOutput($oids, $output);
    }

    private function securityOptions(
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): string {
        if ($securityLevel === 'noAuthNoPriv') {
            return '';
        }

        $options = '-a ' . escapeshellarg($authProtocol) . ' -A ' . escapeshellarg($authPassphrase);
        if ($securityLevel === 'authPriv') {
            $options .= ' -x ' . escapeshellarg($privProtocol) . ' -X ' . escapeshellarg($privPassphrase);
        }

        return $options;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * Execute shell command and return output.
     *
     * @throws PduException
     * @throws SnmpBinaryNotFoundException
     */
    private function executeCommand(string $cmd): string
    {
        $output = $this->runCommand($cmd, 'snmpget');
        if (preg_match('/^No Such (?:Object|Instance)/im', $output)) {
            throw new PduException('SNMP GET failed: object not found');
        }

        return $output;
    }

    private function runCommand(string $cmd, string $binary): string
    {
        if (!function_exists('exec')) {
            throw new PduException('The SNMP binary client requires exec()');
        }

        exec($cmd, $lines, $code);
        if ($code === 127) {
            throw new SnmpBinaryNotFoundException($binary);
        }
        if ($code !== 0 || $lines === []) {
            $output = implode("\n", $lines);
            $reason = preg_match('/Timeout|No Response/i', $output) ? 'timeout' : 'command failed';
            throw new PduException("{$binary}: {$reason} (exit {$code})");
        }

        return implode("\n", $lines);
    }

    /**
     * Parse batch snmpget output and map to OIDs.
     *
     * @param array<string> $oids List of OIDs in order
     * @param string $output Raw command output
     * @return array<string, string> Map of OID => raw SNMP value
     * @throws PduException
     */
    private function parseBatchOutput(array $oids, string $output): array
    {
        $lines = explode("\n", $output);
        $results = [];

        if (count($lines) !== count($oids)) {
            throw new PduException(
                sprintf(
                    'SNMP GET failed: expected %d values, got %d',
                    count($oids),
                    count($lines),
                ),
            );
        }

        foreach ($oids as $i => $oid) {
            $results[$oid] = $lines[$i];
        }

        return $results;
    }

    public function setV1(string $oid, string $type, string $value, string $community): void
    {
        $timeoutSeconds = (int) ceil($this->timeout / 1000000);

        $cmd = sprintf(
            'snmpset -v1 -c %s -t %d -r %d %s %s %s %s 2>&1',
            escapeshellarg($community),
            $timeoutSeconds,
            $this->retries,
            escapeshellarg($this->host),
            escapeshellarg($oid),
            escapeshellarg($type),
            escapeshellarg($value),
        );

        $this->runCommand($cmd, 'snmpset');
    }

    public function setV3(
        string $oid,
        string $type,
        string $value,
        string $username,
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): void {
        $timeoutSeconds = (int) ceil($this->timeout / 1000000);

        $cmd = sprintf(
            'snmpset -v3 -l %s -u %s %s -t %d -r %d %s %s %s %s 2>&1',
            escapeshellarg($securityLevel),
            escapeshellarg($username),
            $this->securityOptions($securityLevel, $authProtocol, $authPassphrase, $privProtocol, $privPassphrase),
            $timeoutSeconds,
            $this->retries,
            escapeshellarg($this->host),
            escapeshellarg($oid),
            escapeshellarg($type),
            escapeshellarg($value),
        );

        $this->runCommand($cmd, 'snmpset');
    }
}
