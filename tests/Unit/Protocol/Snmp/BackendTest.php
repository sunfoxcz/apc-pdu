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
use SNMP;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\Protocol\Clock;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\FreeDsxTransport;
use Sunfox\ApcPdu\Protocol\Snmp\NativeTransport;
use Sunfox\ApcPdu\Protocol\Snmp\Security;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;
use Sunfox\ApcPdu\SnmpBackend;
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

    public function testBackendSelectionAndRedaction(): void
    {
        $clients = [
            ApcPduClient::snmpV1('example', 'hidden-community'),
            ApcPduClient::snmpV3('example', 'hidden-user', 'hidden-auth', 'hidden-priv'),
        ];
        foreach ($clients as $client) {
            self::assertSame(SnmpBackend::FreeDsx, $client->backend);
            self::assertSame('example', $client->host);
            ob_start();
            var_dump($client, $client->pdu()->outlet(1));
            self::assertStringNotContainsString('hidden-', (string) ob_get_clean());
            self::assertStringNotContainsString('hidden-', print_r($client, true));
            self::assertStringNotContainsString('hidden-', var_export($client, true));
        }
        if (extension_loaded('snmp')) {
            $native = ApcPduClient::snmpV1('example', backend: SnmpBackend::Native);
            self::assertSame(SnmpBackend::Native, $native->backend);
            self::assertTrue($native->pdu()->supportsWriting);
        }
    }

    #[TestWith(['', '', 'noAuthNoPriv'])]
    #[TestWith(['auth-test', '', 'authNoPriv'])]
    #[TestWith(['auth-test', 'priv-test', 'authPriv'])]
    public function testSnmpV3Security(string $auth, string $priv, string $level): void
    {
        foreach ([SnmpBackend::Native, SnmpBackend::FreeDsx] as $backend) {
            $security = Security::v3($backend, 'test', $auth, $priv, 'SHA-1', 'aes-128');
            self::assertSame($level, $security->level);
            self::assertSame($backend === SnmpBackend::Native ? 'SHA' : 'sha1', $security->auth);
            self::assertSame($backend === SnmpBackend::Native ? 'AES' : 'aes128', $security->privacy);
        }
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
            fn() => Security::v3(SnmpBackend::Native, 'hidden-user', '', '', 'SHA224', 'AES'),
            fn() => Security::v3(SnmpBackend::Native, 'hidden-user', '', '', 'SHA', 'AES256'),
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
        $security = Security::v3(SnmpBackend::FreeDsx, 'user', 'auth-pass', 'priv-pass', 'SHA', 'AES');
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
            $transport->get(['.1.2.1', '.1.2.2'], ['.1.2.0'], 2, 24),
        );
        self::assertSame([['1.2.2', 0]], $transport->get(['.1.2.2'], [], 0, 24));
        self::assertSame(1, $connected);
    }

    public function testNativeProfilesRemainIsolated(): void
    {
        if (!extension_loaded('snmp')) {
            $this->expectException(\Sunfox\ApcPdu\SnmpNativeNotFoundException::class);
            ApcPduClient::snmpV3('example', 'user', '', backend: SnmpBackend::Native);
            return;
        }
        $transports = [];
        foreach (['one', 'two'] as $i => $user) {
            $session = $this->createMock(SNMP::class);
            $session->expects(self::once())->method('setSecurity')
                ->with('authNoPriv', 'SHA', 'auth-pass', 'AES', '')->willReturn(true);
            $session->method('get')->willReturn(['.1' => (object) ['type' => SNMP_INTEGER, 'value' => $i]]);
            $security = Security::v3(SnmpBackend::Native, $user, 'auth-pass', '', 'SHA', 'AES');
            $factory = static function ($version, $host, $principal) use ($session, $user) {
                self::assertSame($user, $principal);
                return $session;
            };
            $transports[] = new NativeTransport('example', $security, 1_000_000, $factory);
        }
        foreach ([0, 1, 0] as $i) {
            self::assertSame([['.1', $i]], $transports[$i]->get(['.1'], [], 0, 24));
        }
    }

    public function testNativeSessionRecoveryAndLimits(): void
    {
        if (!extension_loaded('snmp')) {
            $this->expectException(\Sunfox\ApcPdu\SnmpNativeNotFoundException::class);
            ApcPduClient::snmpV1('example', backend: SnmpBackend::Native);
            return;
        }
        $first = $this->createMock(SNMP::class);
        $first->method('get')->willReturn(false);
        $first->method('getErrno')->willReturn(SNMP::ERRNO_TIMEOUT);
        $first->expects(self::once())->method('close')->willReturn(true);
        $second = $this->createMock(SNMP::class);
        $second->expects(self::exactly(3))->method('get')->willReturn([
            '.1.2.3' => (object) ['type' => SNMP_INTEGER, 'value' => '101'],
        ]);
        $second->method('getErrno')->willReturn(0);
        $sessions = [$first, $second];
        $factory = static function ($version, $host, $principal, $timeout, $retries) use (&$sessions) {
            self::assertSame(0, $retries);
            self::assertSame(SNMP::VERSION_1, $version);
            self::assertSame(250000, $timeout);
            return array_shift($sessions);
        };
        $native = new NativeTransport('example', new Security('public'), 250000, $factory);
        try {
            $native->get(['.1.2.3'], [], 0, 24);
            self::fail();
        } catch (TimeoutException) {
            self::assertCount(1, $sessions);
        }
        foreach ([24, 29, 24] as $limit) {
            self::assertSame([['.1.2.3', 101]], $native->get(['.1.2.3'], [], 0, $limit));
            self::assertSame($limit, $second->max_oids);
            self::assertSame(SNMP_OID_OUTPUT_NUMERIC, $second->oid_output_format);
        }
    }
}
