<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

enum ReadStatus: string
{
    case Ok = 'ok';
    case TooBig = 'tooBig';
    case Connection = 'timeout-or-connection';
    case Security = 'security';
    case Error = 'error';

    public static function fromDiagnostic(string $message): self
    {
        return match (true) {
            preg_match('/too\s*big|too long|too large/i', $message) === 1 => self::TooBig,
            preg_match(
                '/authenticat|authoriz|unknown (?:user|engine)|security|privacy|'
                . 'decryp|digest|password|time window/i',
                $message,
            ) === 1 => self::Security,
            preg_match('/timeout|timed? out|no response|no message received|unable to send/i', $message) === 1
                => self::Connection,
            default => self::Error,
        };
    }

    public static function securityDetail(string $message): string
    {
        return match (true) {
            preg_match('/time window|not in time/i', $message) === 1 => 'usm-time-window',
            preg_match('/unknown user|unknown security name/i', $message) === 1 => 'usm-unknown-user',
            preg_match('/unknown engine/i', $message) === 1 => 'usm-unknown-engine',
            preg_match('/decryp|encrypt/i', $message) === 1 => 'usm-privacy',
            preg_match('/authoriz/i', $message) === 1 => 'snmp-authorization',
            preg_match('/digest|authenticat|password/i', $message) === 1 => 'usm-authentication',
            default => 'snmp-security-other',
        };
    }
}
