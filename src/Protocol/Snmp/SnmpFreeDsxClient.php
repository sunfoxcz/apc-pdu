<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Closure;
use FreeDSx\Snmp\Exception\ConnectionException;
use FreeDSx\Snmp\Module\Authentication\AuthenticationModule;
use FreeDSx\Snmp\Module\Privacy\AESPrivacyModule;
use FreeDSx\Snmp\Module\Privacy\DESPrivacyModule;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\OidList;
use FreeDSx\Snmp\Protocol\ClientProtocolHandler;
use FreeDSx\Snmp\SnmpClient;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient\LenientSecurityModelModuleFactory;
use Sunfox\ApcPdu\SnmpFreeDsxNotFoundException;
use Throwable;

/**
 * SNMP client using the FreeDSx SNMP library.
 *
 * This client requires the freedsx/snmp package to be installed.
 * Install it with: composer require freedsx/snmp
 */
final class SnmpFreeDsxClient implements SnmpWritableClientInterface
{
    private int $timeoutSeconds;
    private ?SnmpClient $client = null;

    /** @var array<string, mixed> */
    private array $clientOptions = [];

    /**
     * @param null|Closure(array<string, mixed>): SnmpClient $clientFactory
     * @throws SnmpFreeDsxNotFoundException
     */
    public function __construct(
        private string $host,
        int $timeout = 1000000,
        private int $retries = 3,
        private ?Closure $clientFactory = null,
    ) {
        if (!self::isAvailable()) {
            throw new SnmpFreeDsxNotFoundException();
        }

        $this->timeoutSeconds = max(1, (int) ceil($timeout / 1000000));
    }

    public static function isAvailable(): bool
    {
        return class_exists(SnmpClient::class);
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getV1(string $oid, string $community): string
    {
        return $this->getV1Batch([$oid], $community)[$oid];
    }

    public function getV1Batch(array $oids, string $community): array
    {
        return $this->read($oids, ['version' => 1, 'community' => $community]);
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
        return $this->getV3Batch(
            [$oid],
            $username,
            $securityLevel,
            $authProtocol,
            $authPassphrase,
            $privProtocol,
            $privPassphrase,
        )[$oid];
    }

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

        return $this->read($oids, $this->v3Options(
            $username,
            $securityLevel,
            $authProtocol,
            $authPassphrase,
            $privProtocol,
            $privPassphrase,
        ));
    }

    public function setV1(string $oid, string $type, string $value, string $community): void
    {
        $this->write($oid, $type, $value, ['version' => 1, 'community' => $community]);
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
        $this->write($oid, $type, $value, $this->v3Options(
            $username,
            $securityLevel,
            $authProtocol,
            $authPassphrase,
            $privProtocol,
            $privPassphrase,
        ));
    }

    /**
     * @param array<string> $oids
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function read(array $oids, array $options): array
    {
        if ($oids === []) {
            return [];
        }

        $values = [];
        foreach ($this->request(array_values($oids), $options) as $binding) {
            $values[ltrim($binding->getOid(), '.')] = $binding->getValue();
        }

        $results = [];
        foreach ($oids as $oid) {
            $value = $values[ltrim($oid, '.')] ?? throw new PduException("Missing SNMP response for OID: {$oid}");
            $results[$oid] = (string) $value;
        }

        return $results;
    }

    /**
     * @param list<string> $oids
     * @param array<string, mixed> $options
     */
    private function request(array $oids, array $options): OidList
    {
        // FreeDSx does not retry timed-out requests. Only repeat reads.
        $remaining = $this->retries;
        while (true) {
            try {
                return $this->getClient($options)->get(...$oids);
            } catch (Throwable $e) {
                if ($e instanceof ConnectionException) {
                    $this->client = null;
                    if ($remaining-- > 0) {
                        continue;
                    }
                }

                throw new PduException("SNMP GET failed - {$e->getMessage()}", 0, $e);
            }
        }
    }

    /** @param array<string, mixed> $options */
    private function write(string $oid, string $type, string $value, array $options): void
    {
        $binding = match ($type) {
            'i' => Oid::fromInteger($oid, (int) $value),
            's' => Oid::fromString($oid, $value),
            default => throw new PduException("Unsupported SNMP SET type: {$type}"),
        };

        try {
            $this->getClient($options)->set($binding);
        } catch (Throwable $e) {
            if ($e instanceof ConnectionException) {
                $this->client = null;
            }
            throw new PduException("SNMP SET failed for OID: {$oid} - {$e->getMessage()}", 0, $e);
        }
    }

    /** @param array<string, mixed> $options */
    private function getClient(array $options): SnmpClient
    {
        // Keep SNMPv3 discovery state only for the current host and security profile.
        if ($this->client === null || $this->clientOptions !== $options) {
            $this->client = $this->createClient($options);
            $this->clientOptions = $options;
        }

        return $this->client;
    }

    /** @param array<string, mixed> $options */
    private function createClient(array $options): SnmpClient
    {
        $options['host'] = $this->host;
        $options['timeout_read'] = $this->timeoutSeconds;
        if ($options['version'] === 3) {
            // Accept plaintext USM reports for time synchronization on APC devices.
            $options['_protocol_handler'] = new ClientProtocolHandler(
                $options,
                securityModelFactory: new LenientSecurityModelModuleFactory(),
            );
        }

        return $this->clientFactory === null ? new SnmpClient($options) : ($this->clientFactory)($options);
    }

    /** @return array<string, mixed> */
    private function v3Options(
        string $username,
        string $securityLevel,
        string $authProtocol,
        string $authPassphrase,
        string $privProtocol,
        string $privPassphrase,
    ): array {
        if (!in_array($securityLevel, ['noAuthNoPriv', 'authNoPriv', 'authPriv'], true)) {
            throw new PduException('Unknown SNMPv3 security level');
        }

        $options = [
            'version' => 3,
            'user' => $username,
            'use_auth' => $securityLevel !== 'noAuthNoPriv',
            'use_priv' => $securityLevel === 'authPriv',
        ];
        if ($options['use_auth']) {
            $auth = strtolower(str_replace('-', '', $authProtocol));
            $auth = $auth === 'sha' ? 'sha1' : $auth;
            if (!in_array($auth, AuthenticationModule::supports(), true)) {
                throw new PduException('Unsupported FreeDSx authentication protocol');
            }
            $options['auth_mech'] = $auth;
            $options['auth_pwd'] = $authPassphrase;
        }
        if ($options['use_priv']) {
            $priv = strtolower($privProtocol);
            $priv = $priv === 'aes' ? 'aes128' : $priv;
            if (!in_array($priv, [...AESPrivacyModule::supports(), ...DESPrivacyModule::supports()], true)) {
                throw new PduException('Unsupported FreeDSx privacy protocol');
            }
            $options['priv_mech'] = $priv;
            $options['priv_pwd'] = $privPassphrase;
        }

        return $options;
    }
}
