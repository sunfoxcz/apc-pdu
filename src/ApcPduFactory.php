<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpNativeClient;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV1Provider;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV3Provider;

final class ApcPduFactory
{
    /**
     * Create an SNMPv1 connection using PHP's native SNMP functions.
     *
     * Batch reads issue one request per OID.
     */
    public static function snmpV1Native(
        string $host,
        string $community = 'public',
        int $outletsPerPdu = 24,
        int $timeout = 1000000,
        int $retries = 3,
    ): ApcPdu {
        $client = new SnmpNativeClient($host, $timeout, $retries);

        return new ApcPdu(
            new SnmpV1Provider($client, $community, $outletsPerPdu),
        );
    }

    /**
     * Create an SNMPv1 connection using the FreeDSx SNMP library.
     *
     * Requires freedsx/snmp 0.5.3 or later.
     *
     * @throws SnmpFreeDsxNotFoundException
     */
    public static function snmpV1FreeDsx(
        string $host,
        string $community = 'public',
        int $outletsPerPdu = 24,
        int $timeout = 1000000,
        int $retries = 3,
    ): ApcPdu {
        $client = new SnmpFreeDsxClient($host, $timeout, $retries);

        return new ApcPdu(
            new SnmpV1Provider($client, $community, $outletsPerPdu),
        );
    }

    /**
     * Create SNMPv1 connection with automatic client discovery.
     *
     * Prefer FreeDSx for batch reads, falling back to ext-snmp if FreeDSx is unavailable.
     *
     * @throws NoSnmpClientAvailableException
     */
    public static function snmpV1(
        string $host,
        string $community = 'public',
        int $outletsPerPdu = 24,
        int $timeout = 1000000,
        int $retries = 3,
    ): ApcPdu {
        $client = self::detectClient($host, $timeout, $retries);

        return new ApcPdu(
            new SnmpV1Provider($client, $community, $outletsPerPdu),
        );
    }

    /**
     * Create an SNMPv3 connection using PHP's native SNMP functions.
     *
     * Batch reads issue one request per OID.
     */
    public static function snmpV3Native(
        string $host,
        string $username,
        string $authPassphrase,
        string $privPassphrase = '',
        string $authProtocol = 'SHA',
        string $privProtocol = 'AES',
        int $outletsPerPdu = 24,
        int $timeout = 1000000,
        int $retries = 3,
    ): ApcPdu {
        $client = new SnmpNativeClient($host, $timeout, $retries);

        return new ApcPdu(
            new SnmpV3Provider(
                $client,
                $username,
                $authPassphrase,
                $privPassphrase,
                $authProtocol,
                $privProtocol,
                $outletsPerPdu,
            ),
        );
    }

    /**
     * Create an SNMPv3 connection using the FreeDSx SNMP library.
     *
     * Requires freedsx/snmp 0.5.3 or later.
     *
     * @throws SnmpFreeDsxNotFoundException
     */
    public static function snmpV3FreeDsx(
        string $host,
        string $username,
        string $authPassphrase,
        string $privPassphrase = '',
        string $authProtocol = 'SHA',
        string $privProtocol = 'AES',
        int $outletsPerPdu = 24,
        int $timeout = 1000000,
        int $retries = 3,
    ): ApcPdu {
        $client = new SnmpFreeDsxClient($host, $timeout, $retries);

        return new ApcPdu(
            new SnmpV3Provider(
                $client,
                $username,
                $authPassphrase,
                $privPassphrase,
                $authProtocol,
                $privProtocol,
                $outletsPerPdu,
            ),
        );
    }

    /**
     * Create SNMPv3 connection with automatic client discovery.
     *
     * Prefer FreeDSx for batch reads, falling back to ext-snmp if FreeDSx is unavailable.
     *
     * @throws NoSnmpClientAvailableException
     */
    public static function snmpV3(
        string $host,
        string $username,
        string $authPassphrase,
        string $privPassphrase = '',
        string $authProtocol = 'SHA',
        string $privProtocol = 'AES',
        int $outletsPerPdu = 24,
        int $timeout = 1000000,
        int $retries = 3,
    ): ApcPdu {
        $client = self::detectClient($host, $timeout, $retries);

        return new ApcPdu(
            new SnmpV3Provider(
                $client,
                $username,
                $authPassphrase,
                $privPassphrase,
                $authProtocol,
                $privProtocol,
                $outletsPerPdu,
            ),
        );
    }

    private static function detectClient(string $host, int $timeout, int $retries): SnmpClientInterface
    {
        return match (true) {
            SnmpFreeDsxClient::isAvailable() => new SnmpFreeDsxClient($host, $timeout, $retries),
            SnmpNativeClient::isAvailable() => new SnmpNativeClient($host, $timeout, $retries),
            default => throw new NoSnmpClientAvailableException(),
        };
    }
}
