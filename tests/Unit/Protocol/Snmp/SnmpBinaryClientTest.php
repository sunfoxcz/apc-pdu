<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpBinaryClient;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpWritableClientInterface;
use Sunfox\ApcPdu\SnmpBinaryNotFoundException;

class SnmpBinaryClientTest extends TestCase
{
    public function testImplementsInterface(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $this->assertInstanceOf(SnmpClientInterface::class, $client);
    }

    public function testImplementsWritableInterface(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $this->assertInstanceOf(SnmpWritableClientInterface::class, $client);
    }

    public function testGetHostReturnsHost(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $this->assertSame('192.168.1.100', $client->getHost());
    }

    public function testGetV1BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $result = $client->getV1Batch([], 'public');

        $this->assertSame([], $result);
    }

    public function testGetV3BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $result = $client->getV3Batch(
            [],
            'monitor',
            'authPriv',
            'SHA',
            'authpass',
            'AES',
            'privpass',
        );

        $this->assertSame([], $result);
    }

    public function testSnmpBinaryNotFoundExceptionHasHelpfulMessage(): void
    {
        $exception = new SnmpBinaryNotFoundException('snmpget');

        $this->assertStringContainsString('snmpget', $exception->getMessage());
        $this->assertStringContainsString('not found', $exception->getMessage());
        $this->assertStringContainsString('apt-get install snmp', $exception->getMessage());
    }

    public function testAuthenticationOptionsAndCommandFailuresWithFakeBinary(): void
    {
        if (!function_exists('exec') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Requires a POSIX shell and exec().');
        }

        $dir = sys_get_temp_dir() . '/apc-snmp-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = getenv('PATH');
        try {
            file_put_contents($dir . '/snmpget', <<<'SH'
#!/bin/sh
case "$*" in
    *-X*) exit 2 ;;
    *-A*) echo authenticated ;;
    *error*) echo denied >&2; exit 1 ;;
    *) echo plain ;;
esac
SH
            );
            chmod($dir . '/snmpget', 0700);
            putenv('PATH=' . $dir);
            $client = new SnmpBinaryClient('unused');
            $this->assertSame('plain', $client->getV3('.1', 'user', 'noAuthNoPriv', 'SHA', '', 'AES', ''));
            $this->assertSame('authenticated', $client->getV3('.1', 'user', 'authNoPriv', 'SHA', 'pass', 'AES', ''));
            $this->expectException(\Sunfox\ApcPdu\PduException::class);
            $client->getV1('.1', 'error');
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            unlink($dir . '/snmpget');
            rmdir($dir);
        }
    }
}
