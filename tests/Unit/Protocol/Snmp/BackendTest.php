<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use FreeDSx\Snmp\Exception\ConnectionException as FreeConnection;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\OidList;
use FreeDSx\Snmp\SnmpClient;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\Protocol\Clock;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\FreeDsxTransport;
use Sunfox\ApcPdu\Protocol\Snmp\Security;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\WriteUnconfirmedException;

final class BackendTest extends TestCase
{
    #[TestWith(['snmpV1'])]
    #[TestWith(['snmpV3'])]
    public function testDefaultTimeoutAndRetries(string $factory): void
    {
        $timeout = new \ReflectionParameter([ApcPduClient::class, $factory], 'timeout');
        $retries = new \ReflectionParameter([ApcPduClient::class, $factory], 'retries');
        self::assertSame(3_000_000, $timeout->getDefaultValue());
        self::assertSame(0, $retries->getDefaultValue());
    }

    public function testClientConstructionAndRedaction(): void
    {
        $clients = [
            ApcPduClient::snmpV1('example', 'hidden-community'),
            ApcPduClient::snmpV3('example', 'hidden-user', 'hidden-auth', 'hidden-priv'),
        ];
        foreach ($clients as $client) {
            self::assertTrue($client->pdu()->supportsWriting);
            self::assertSame('example', $client->host);
            ob_start();
            var_dump($client, $client->pdu()->outlet(1));
            self::assertStringNotContainsString('hidden-', (string) ob_get_clean());
            self::assertStringNotContainsString('hidden-', print_r($client, true));
            self::assertStringNotContainsString('hidden-', var_export($client, true));
        }
    }

    #[TestWith(['', '', 'noAuthNoPriv'])]
    #[TestWith(['auth-test', '', 'authNoPriv'])]
    #[TestWith(['auth-test', 'priv-test', 'authPriv'])]
    public function testSnmpV3Security(string $auth, string $priv, string $level): void
    {
        $security = Security::v3('test', $auth, $priv, 'SHA-1', 'aes-128');
        self::assertSame($level, $security->level);
        self::assertSame('sha1', $security->auth);
        self::assertSame('aes128', $security->privacy);
    }

    public function testInvalidOptionsAreLocal(): void
    {
        foreach (
            [
            fn() => ApcPduClient::snmpV1('example', timeout: 0),
            fn() => ApcPduClient::snmpV1('example', retries: -1),
            fn() => ApcPduClient::snmpV3('example', 'hidden-user', '', 'hidden-pass'),
            fn() => ApcPduClient::snmpV3('example', 'hidden-user', '', authProtocol: 'BAD'),
            fn() => ApcPduClient::snmpV3('example', 'hidden-user', 'hidden-auth', privProtocol: 'BAD'),
            ] as $call
        ) {
            try {
                $call();
                self::fail();
            } catch (InvalidArgumentException $error) {
                self::assertStringNotContainsString('hidden-', (string) $error);
            }
        }
    }

    public function testFreeDsxV1RecoveryAndSensitiveExceptionChain(): void
    {
        $first = $this->createMock(SnmpClient::class);
        $first->expects(self::once())->method('get')->willThrowException(new FreeConnection('timeout'));
        $second = $this->createMock(SnmpClient::class);
        $second->expects(self::once())->method('get')->willReturnCallback(
            fn(string $oid) => new OidList(Oid::fromInteger($oid, 1))
        );
        $second->expects(self::once())->method('set')->willThrowException(new FreeConnection('test-secret'));
        $queue = [$first, $second];
        $factory = static function ($options) use (&$queue) {
            self::assertSame(1, $options['version']);
            self::assertSame(0, $options['udp_retry']);
            return array_shift($queue);
        };
        $transport = new FreeDsxTransport('example', new Security('test-secret'), 1000, $factory);
        $provider = new SnmpProvider('example', $transport, new ReadOptions(1000, 3));
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        self::assertSame(10.0, $pdu->getPower());
        try {
            $pdu->resetEnergy();
            self::fail();
        } catch (WriteUnconfirmedException $error) {
            self::assertStringNotContainsString('test-secret', (string) $error);
            self::assertNotNull($error->getPrevious());
            self::assertNull($error->getPrevious()->getPrevious());
        }
    }

    public function testSessionSetupConsumesBudgetBeforeSending(): void
    {
        $clock = new class extends Clock {
            public float $now = 0;
            public function milliseconds(): float
            {
                return $this->now;
            }
        };
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects(self::never())->method('get');
        $factory = static function () use ($snmp, $clock) {
            $clock->now = 15;
            return $snmp;
        };
        $transport = new FreeDsxTransport('example', new Security('public'), 10000, $factory);
        $provider = new SnmpProvider('example', $transport, new ReadOptions(10000, 3, clock: $clock));
        $this->expectException(TimeoutException::class);
        ApcPduClient::fromProvider($provider)->pdu()->getInventory(20);
    }

    public function testFreeDsxBulkUsesZeroNonRepeatersAndTheSameSession(): void
    {
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects(self::once())->method('getBulk')->with(2, 0, '.1.2.0')->willReturn(new OidList(
            Oid::fromInteger('1.2.1', 42),
            new Oid('1.2.2', null, Oid::STATUS_END_OF_MIB_VIEW),
        ));
        $snmp->expects(self::once())->method('get')->willReturn(new OidList(Oid::fromInteger('1.2.2', 0)));
        $security = Security::v3('user', 'auth-pass', 'priv-pass', 'SHA', 'AES');
        $connected = 0;
        $factory = static function ($options) use (&$connected, $snmp) {
            $connected++;
            self::assertTrue($options['use_auth'] && $options['use_priv']);
            self::assertSame('sha1', $options['auth_mech']);
            self::assertSame('aes128', $options['priv_mech']);
            return $snmp;
        };
        $transport = new FreeDsxTransport('example', $security, 1_000_000, $factory);
        self::assertSame(
            [['1.2.1', 42], ['1.2.2', null]],
            $transport->get(['.1.2.1', '.1.2.2'], ['.1.2.0'], 2),
        );
        self::assertSame([['1.2.2', 0]], $transport->get(['.1.2.2'], [], 0));
        self::assertSame(1, $connected);
    }
}
