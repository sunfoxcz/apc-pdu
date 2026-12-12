<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\PduException;

/**
 * SNMP client using PHP's native snmpget() and snmp3_get() functions.
 *
 * This client is portable and works without external binary dependencies,
 * but batch operations loop over OIDs calling single-get (slower).
 */
final class SnmpNativeClient implements SnmpWritableClientInterface
{
    public function __construct(
        private string $host,
        private int $timeout = 1000000,
        private int $retries = 3,
    ) {
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('snmp');
    }

    public function getV1(string $oid, string $community): string
    {
        if (!function_exists('snmpget')) {
            throw new PduException('Native SNMP requires the PHP snmp extension');
        }

        $result = @snmpget($this->host, $community, $oid, $this->timeout, $this->retries);

        if ($result === false) {
            $error = error_get_last();
            throw new PduException("SNMP GET failed for OID: {$oid}" . ($error ? " - {$error['message']}" : ''));
        }

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function getV1Batch(array $oids, string $community): array
    {
        if ($oids === []) {
            return [];
        }

        $results = [];
        foreach ($oids as $oid) {
            $results[$oid] = $this->getV1($oid, $community);
        }

        return $results;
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
        if (!function_exists('snmp3_get')) {
            throw new PduException('Native SNMP requires the PHP snmp extension');
        }

        $result = @snmp3_get(
            $this->host,
            $username,
            $securityLevel,
            $authProtocol,
            $authPassphrase,
            $privProtocol,
            $privPassphrase,
            $oid,
            $this->timeout,
            $this->retries,
        );

        if ($result === false) {
            $error = error_get_last();
            throw new PduException("SNMP GET failed for OID: {$oid}" . ($error ? " - {$error['message']}" : ''));
        }

        return $result;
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

        $results = [];
        foreach ($oids as $oid) {
            $results[$oid] = $this->getV3(
                $oid,
                $username,
                $securityLevel,
                $authProtocol,
                $authPassphrase,
                $privProtocol,
                $privPassphrase,
            );
        }

        return $results;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function setV1(string $oid, string $type, string $value, string $community): void
    {
        if (!function_exists('snmpset')) {
            throw new PduException('Native SNMP requires the PHP snmp extension');
        }

        $result = @snmpset($this->host, $community, $oid, $type, $value, $this->timeout, $this->retries);

        if ($result === false) {
            $error = error_get_last();
            throw new PduException("SNMP SET failed for OID: {$oid}" . ($error ? " - {$error['message']}" : ''));
        }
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
        if (!function_exists('snmp3_set')) {
            throw new PduException('Native SNMP requires the PHP snmp extension');
        }

        $result = @snmp3_set(
            $this->host,
            $username,
            $securityLevel,
            $authProtocol,
            $authPassphrase,
            $privProtocol,
            $privPassphrase,
            $oid,
            $type,
            $value,
            $this->timeout,
            $this->retries,
        );

        if ($result === false) {
            $error = error_get_last();
            throw new PduException("SNMP SET failed for OID: {$oid}" . ($error ? " - {$error['message']}" : ''));
        }
    }
}
