<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Console;

use RuntimeException;
use Sunfox\ApcPdu\ApcPduClient;
use Symfony\Component\Dotenv\Dotenv;
use Throwable;

/** @internal */
final class Connection
{
    public static function fromDirectory(string $directory, bool $v1): ApcPduClient
    {
        $keys = $v1
            ? ['PDU_HOST', 'PDU_SNMP_COMMUNITY']
            : ['PDU_HOST', 'PDU_SNMP_USER', 'PDU_SNMP_AUTH_PASS', 'PDU_SNMP_PRIV_PASS'];
        $values = [];
        foreach ($keys as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $values[$key] = $value;
            }
        }

        $path = $directory . '/.env';
        if (count($values) < count($keys) && is_file($path)) {
            try {
                $contents = @file_get_contents($path);
                if ($contents === false) {
                    throw new RuntimeException();
                }
                $values += (new Dotenv())->parse($contents, $path);
            } catch (Throwable) {
                throw new RuntimeException('Could not read .env. Check permissions, syntax and matching quotes.');
            }
        }

        $host = $values['PDU_HOST'] ?? '';
        if ($host === '') {
            throw new RuntimeException('Set PDU_HOST in the environment or .env file.');
        }
        if ($v1) {
            return ApcPduClient::snmpV1($host, $values['PDU_SNMP_COMMUNITY'] ?? 'public');
        }
        if (($values['PDU_SNMP_USER'] ?? '') === '' || !isset($values['PDU_SNMP_AUTH_PASS'])) {
            throw new RuntimeException('Set PDU_SNMP_USER and PDU_SNMP_AUTH_PASS for SNMPv3 or use --v1.');
        }
        return ApcPduClient::snmpV3(
            $host,
            $values['PDU_SNMP_USER'],
            $values['PDU_SNMP_AUTH_PASS'],
            $values['PDU_SNMP_PRIV_PASS'] ?? '',
        );
    }
}
