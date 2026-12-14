<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Sunfox\ApcPdu\Protocol\Snmp\Security;
use Sunfox\ApcPdu\SnmpBackend;

final readonly class Credentials
{
    /** @param string $address Numeric IPv4 address, validated before a client can be created. */
    private function __construct(
        public string $address,
        public Security $security,
    ) {
    }

    public static function fromEnvironment(SnmpBackend $backend): self
    {
        $host = getenv('PDU_HOST');
        $approved = getenv('PDU_BENCHMARK_APPROVED_HOST');
        if (
            $host === false || $host !== $approved
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        ) {
            throw new CliError('Set PDU_HOST and PDU_BENCHMARK_APPROVED_HOST to the same approved IPv4 address.');
        }
        $user = getenv('PDU_SNMP_USER');
        $auth = getenv('PDU_SNMP_AUTH_PASS');
        $priv = getenv('PDU_SNMP_PRIV_PASS');
        if (
            $user === false || $user === '' || $auth === false || $priv === false
            || strlen($auth) < 8 || strlen($priv) < 8
        ) {
            throw new CliError('Set the SNMPv3 username and both passphrases (at least 8 bytes each).');
        }
        return new self($host, Security::v3($backend, $user, $auth, $priv, 'SHA', 'AES'));
    }
}
