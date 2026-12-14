<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

use InvalidArgumentException;
use SensitiveParameter;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\FreeDsxTransport;
use Sunfox\ApcPdu\Protocol\Snmp\Security;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;

final readonly class ApcPduClient
{
    private const DEFAULT_TIMEOUT_MICROS = 3_000_000;

    public string $host;

    private function __construct(#[SensitiveParameter] private ProtocolProviderInterface $provider)
    {
        $this->host = $provider->getHost();
    }

    public static function fromProvider(#[SensitiveParameter] ProtocolProviderInterface $provider): self
    {
        return new self($provider);
    }

    public static function snmpV1(
        string $host,
        #[SensitiveParameter] string $community = 'public',
        int $timeout = self::DEFAULT_TIMEOUT_MICROS,
        int $retries = 0,
    ): self {
        return self::create($host, new Security($community), $timeout, $retries);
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
    ): self {
        if ($privPassphrase !== '' && $authPassphrase === '') {
            throw new InvalidArgumentException('Privacy requires authentication.');
        }
        $security = Security::v3($username, $authPassphrase, $privPassphrase, $authProtocol, $privProtocol);
        return self::create($host, $security, $timeout, $retries);
    }

    private static function create(
        string $host,
        #[SensitiveParameter] Security $security,
        int $timeout,
        int $retries,
    ): self {
        if ($timeout <= 0 || $retries < 0) {
            throw new InvalidArgumentException('Expected a positive timeout and nonnegative retry count.');
        }
        $transport = new FreeDsxTransport($host, $security, $timeout);
        $options = new ReadOptions($timeout, $retries, $security->version === 3 ? 12 : 0);
        return new self(new SnmpProvider($host, $transport, $options));
    }

    public function pdu(int $index = 1): ApcPdu
    {
        return new ApcPdu($this->provider, $index);
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host];
    }
}
