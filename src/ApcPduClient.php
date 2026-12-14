<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

use FreeDSx\Snmp\SnmpClient;
use InvalidArgumentException;
use SensitiveParameter;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\FreeDsxTransport;
use Sunfox\ApcPdu\Protocol\Snmp\NativeTransport;
use Sunfox\ApcPdu\Protocol\Snmp\Security;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;

final readonly class ApcPduClient
{
    private const DEFAULT_TIMEOUT_MICROS = 3_000_000;

    public string $host;

    private function __construct(
        #[SensitiveParameter] private ProtocolProviderInterface $provider,
        public ?SnmpBackend $backend,
    ) {
        $this->host = $provider->getHost();
    }

    public static function fromProvider(#[SensitiveParameter] ProtocolProviderInterface $provider): self
    {
        return new self($provider, null);
    }

    public static function snmpV1(
        string $host,
        #[SensitiveParameter] string $community = 'public',
        int $timeout = self::DEFAULT_TIMEOUT_MICROS,
        int $retries = 0,
        SnmpBackend $backend = SnmpBackend::Auto,
    ): self {
        $backend = self::select($backend, $timeout, $retries);
        return self::create($host, $backend, new Security($community), $timeout, $retries);
    }

    public static function snmpV3(
        string $host,
        #[SensitiveParameter] string $username,
        #[SensitiveParameter] string $authPassphrase,
        #[SensitiveParameter] string $privPassphrase = '',
        string $authProtocol = 'SHA',
        string $privProtocol = 'AES',
        int $timeout = self::DEFAULT_TIMEOUT_MICROS,
        int $retries = 0,
        SnmpBackend $backend = SnmpBackend::Auto,
    ): self {
        if ($privPassphrase !== '' && $authPassphrase === '') {
            throw new InvalidArgumentException('Privacy requires authentication.');
        }
        $backend = self::select($backend, $timeout, $retries);
        $security = Security::v3($backend, $username, $authPassphrase, $privPassphrase, $authProtocol, $privProtocol);
        return self::create($host, $backend, $security, $timeout, $retries);
    }

    private static function select(SnmpBackend $backend, int $timeout, int $retries): SnmpBackend
    {
        if ($timeout <= 0 || $retries < 0) {
            throw new InvalidArgumentException('Expected a positive timeout and nonnegative retry count.');
        }
        if ($backend !== SnmpBackend::Native && class_exists(SnmpClient::class)) {
            return SnmpBackend::FreeDsx;
        }
        if ($backend === SnmpBackend::FreeDsx) {
            throw new SnmpFreeDsxNotFoundException();
        }
        if (extension_loaded('snmp')) {
            return SnmpBackend::Native;
        }
        if ($backend === SnmpBackend::Native) {
            throw new SnmpNativeNotFoundException('Native SNMP requires ext-snmp.');
        }
        throw new NoSnmpClientAvailableException();
    }

    private static function create(
        string $host,
        SnmpBackend $backend,
        #[SensitiveParameter] Security $security,
        int $timeout,
        int $retries,
    ): self {
        $free = $backend === SnmpBackend::FreeDsx;
        $transport = $free ? new FreeDsxTransport($host, $security, $timeout)
            : new NativeTransport($host, $security, $timeout);
        $options = new ReadOptions($timeout, $retries, $free && $security->version === 3 ? 12 : 0);
        return new self(new SnmpProvider($host, $transport, $options), $backend);
    }

    public function pdu(int $index = 1): ApcPdu
    {
        return new ApcPdu($this->provider, $index);
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'backend' => $this->backend];
    }
}
