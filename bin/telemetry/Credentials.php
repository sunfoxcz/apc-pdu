<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

final class Credentials
{
    /** @param string $address Numeric IPv4 address, validated before a client can be created. */
    private function __construct(
        public readonly string $address,
        public readonly string $user,
        #[\SensitiveParameter] public readonly string $auth,
        #[\SensitiveParameter] public readonly string $priv,
    ) {
    }

    public static function fromEnvironment(): self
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
        return new self($host, $user, $auth, $priv);
    }
}
