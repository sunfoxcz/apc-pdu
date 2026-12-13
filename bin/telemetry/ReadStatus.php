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
}
