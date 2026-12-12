<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpNativeClient;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpWritableClientInterface;

class SnmpNativeClientTest extends TestCase
{
    public function testImplementsInterface(): void
    {
        $client = new SnmpNativeClient('192.168.1.100');

        $this->assertInstanceOf(SnmpClientInterface::class, $client);
    }

    public function testImplementsWritableInterface(): void
    {
        $client = new SnmpNativeClient('192.168.1.100');

        $this->assertInstanceOf(SnmpWritableClientInterface::class, $client);
    }

    public function testGetHostReturnsHost(): void
    {
        $client = new SnmpNativeClient('192.168.1.100');

        $this->assertSame('192.168.1.100', $client->getHost());
    }

    public function testGetV1BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpNativeClient('192.168.1.100');

        $result = $client->getV1Batch([], 'public');

        $this->assertSame([], $result);
    }

    public function testGetV3BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpNativeClient('192.168.1.100');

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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[RequiresPhpExtension('snmp')]
    public function testNativeCallsUseConfiguredReadRetriesAndNeverRepeatWrites(): void
    {
        require __DIR__ . '/NativeFunctions.php';

        $client = new SnmpNativeClient('unused', 500000, 2);
        $auth = ['user', 'authPriv', 'SHA', 'auth', 'AES', 'priv'];
        $this->assertSame([
            '.1' => 'unused public .1 500000 2',
            '.2' => 'unused public .2 500000 2',
        ], $client->getV1Batch(['.1', '.2'], 'public'));
        $this->assertSame([
            '.1' => 'unused user authPriv SHA auth AES priv .1 500000 2',
        ], $client->getV3Batch(['.1'], ...$auth));

        $client->setV1('.1', 's', 'Server', 'private');
        $client->setV3('.2', 'i', '2', ...$auth);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[RequiresPhpExtension('snmp')]
    #[TestWith(['getV1', 'GET', ['missing', 'public']])]
    #[TestWith(['getV3', 'GET', ['missing', 'user', 'noAuthNoPriv', '', '', '', '']])]
    #[TestWith(['setV1', 'SET', ['missing', 's', 'name', 'private']])]
    #[TestWith(['setV3', 'SET', ['missing', 's', 'name', 'user', 'authNoPriv', 'SHA', 'auth', '', '']])]
    public function testNativeFailuresBecomePduExceptions(string $method, string $operation, array $arguments): void
    {
        require __DIR__ . '/NativeFunctions.php';

        $this->expectException(PduException::class);
        $this->expectExceptionMessage("SNMP {$operation} failed for OID: missing");
        (new SnmpNativeClient('unused'))->$method(...$arguments);
    }
}
