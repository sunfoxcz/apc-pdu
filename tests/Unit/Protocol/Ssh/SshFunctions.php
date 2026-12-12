<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Ssh;

// Isolated SSH tests use an in-memory shell and advance time without sleeping.
function ssh2_connect(string $host, int $port): string|false
{
    return $port === 2222 ? $host : false;
}

function ssh2_auth_password(string $host, string $username, string $password): bool
{
    return $username === 'monitor' && $password === 'test';
}

function ssh2_shell(string $host, mixed ...$options): mixed
{
    return $host === 'no-shell' ? false : fopen('php://memory', 'w+');
}

function fwrite(mixed $stream, string $command): int|false
{
    static $broken = null;
    if ($stream === $broken) {
        return false;
    }
    if ($command === "short\n") {
        $broken = $stream;
        return 2;
    }

    rewind($stream);
    ftruncate($stream, 0);
    \fwrite($stream, $command . "E000: Success\n0.25 kW\napc>");
    rewind($stream);
    return strlen($command);
}

function microtime(bool $asFloat): float
{
    static $time = 0.0;
    $time += 0.01;
    return $time;
}

function usleep(int $microseconds): void
{
}
