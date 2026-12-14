<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Closure;
use FreeDSx\Snmp\Exception\ConnectionException as FreeConnection;
use FreeDSx\Snmp\Exception\SnmpRequestException;
use FreeDSx\Snmp\Message\ErrorStatus;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\Response\ReportResponse;
use FreeDSx\Snmp\SnmpClient;
use FreeDSx\Snmp\Value\IntegerValue;
use FreeDSx\Snmp\Value\StringValue;
use FreeDSx\Socket\Exception\ConnectionException as SocketConnection;
use FreeDSx\Socket\Exception\PartialMessageException;
use SensitiveParameter;
use SensitiveParameterValue;
use Sunfox\ApcPdu\AccessDeniedException;
use Sunfox\ApcPdu\AuthenticationException;
use Sunfox\ApcPdu\ConnectionException;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient\DatagramSocket;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient\LenientSecurityModelModuleFactory;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient\ObservedProtocol;
use Sunfox\ApcPdu\Protocol\TooBigException;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\WriteRejectedException;
use Sunfox\ApcPdu\WriteUnconfirmedException;
use Throwable;

/** @internal */
final class FreeDsxTransport implements Transport
{
    // Both vendor objects contain raw credentials. Hide them from var_export as well as debug dumps.
    private ?SensitiveParameterValue $session = null;
    private array $requests = [null, null];

    /** @param null|Closure(array): SnmpClient $factory */
    public function __construct(
        private readonly string $host,
        #[SensitiveParameter] private readonly Security $security,
        private readonly int $timeout,
        private readonly ?Closure $factory = null,
    ) {
    }

    private function connect(): SensitiveParameterValue
    {
        [$principal, $auth, $priv] = $this->security->credentials();
        $options = [
            'version' => $this->security->version,
            'host' => $this->host,
            'udp_retry' => 0,
            'timeout_connect' => $this->timeout / 1_000_000,
            'timeout_read' => (int) ceil($this->timeout / 1_000_000),
        ];
        if ($this->security->version === 1) {
            $options['community'] = $principal;
        } else {
            $options += [
                'user' => $principal, 'use_auth' => $auth !== '', 'use_priv' => $priv !== '',
                'auth_mech' => $this->security->auth, 'auth_pwd' => $auth,
                'priv_mech' => $this->security->privacy, 'priv_pwd' => $priv,
            ];
        }
        if ($this->factory !== null) {
            return new SensitiveParameterValue([($this->factory)($options), null]);
        }
        $socket = new DatagramSocket(null, [
            'transport' => 'udp', 'buffer_size' => 65507, 'port' => 161,
            'timeout_connect' => $options['timeout_connect'], 'timeout_micros' => $this->timeout,
        ]);
        $socket->connect($this->host);
        $handler = new ObservedProtocol(
            $options,
            $socket,
            securityModelFactory: new LenientSecurityModelModuleFactory(),
        );
        $options['_protocol_handler'] = $handler;
        return new SensitiveParameterValue([new SnmpClient($options), $handler]);
    }

    public function lastRequests(): array
    {
        return $this->requests;
    }

    public function get(
        array $oids,
        array $roots,
        int $rows,
        int $maxOids,
        ?\Closure $beforeSend = null,
    ): array {
        $handler = null;
        try {
            [$client, $handler] = $this->begin(false);
            if ($handler !== null) {
                $handler->beforeSend = $beforeSend;
            } else {
                $beforeSend?->__invoke();
            }
            $reply = $rows ? $client->getBulk($rows, 0, ...$roots) : $client->get(...$oids);
            $bindings = [];
            foreach ($reply as $oid) {
                $value = $oid->getValue();
                $raw = match (true) {
                    $value === null => null,
                    $value instanceof IntegerValue => $value->getValue(),
                    $value instanceof StringValue => (string) $value,
                    default => new InvalidResponseException('Unexpected FreeDSx value type.'),
                };
                $bindings[] = [$oid->getOid(), $raw];
            }
            return $bindings;
        } catch (Throwable $failure) {
            throw $this->failure($failure, false);
        } finally {
            if ($handler !== null) {
                $handler->beforeSend = null;
            }
            $this->requests = [$handler?->dataSends, $handler?->discoverySends];
        }
    }

    public function set(string $oid, int|string $value): void
    {
        try {
            $binding = is_int($value) ? Oid::fromInteger($oid, $value) : Oid::fromString($oid, $value);
            [$client] = $this->begin(true);
            $reply = $client->set($binding)->getResponse()->getOids();
            $first = $reply->first();
            if (
                count($reply) !== 1 || !$first || ltrim($first->getOid(), '.') !== ltrim($oid, '.')
                || !$first->getValue()?->equals($value)
            ) {
                throw new WriteUnconfirmedException('Invalid SET confirmation.');
            }
        } catch (Throwable $failure) {
            throw $this->failure($failure, true);
        }
    }

    /** @return array{SnmpClient, ?ObservedProtocol} */
    private function begin(bool $write): array
    {
        [$client, $handler] = ($this->session ??= $this->connect())->getValue();
        if ($handler !== null) {
            $handler->dataSends = $handler->discoverySends = 0;
            $handler->writing = $write;
        }
        return [$client, $handler];
    }

    private function failure(#[SensitiveParameter] Throwable $error, bool $write): PduException
    {
        if ($error instanceof TimeoutException) {
            return new TimeoutException('Insufficient time remaining for SNMP request.');
        }
        $cause = $this->security->safeCause($error);
        if ($error instanceof FreeConnection || $error instanceof SocketConnection) {
            $this->session = null;
            if ($error->getPrevious()?->getPrevious() instanceof PartialMessageException) {
                return new InvalidResponseException('Incomplete SNMP datagram.', 0, $cause);
            }
            return preg_match('/no message received|timed? out|timeout/i', $error->getMessage())
                ? new TimeoutException('FreeDSx timeout.', 0, $cause)
                : new ConnectionException('FreeDSx connection lost.', 0, $cause);
        }
        if ($error instanceof SnmpRequestException) {
            $status = $error->getCode();
            if ($status === ErrorStatus::TOO_BIG) {
                return new TooBigException('FreeDSx response too big.');
            }
            if (in_array($status, [ErrorStatus::NO_ACCESS, ErrorStatus::AUTHORIZATION_ERROR], true)) {
                return new AccessDeniedException('SNMP access denied.');
            }
            $response = $error->getResponse();
            if ($response instanceof ReportResponse) {
                $oid = $response->getOids()->first()?->getOid() ?? '';
                if (preg_match('/^\.?1\.3\.6\.1\.6\.3\.15\.1\.1\.[1356]\.0$/D', $oid)) {
                    return new AuthenticationException('SNMPv3 credentials rejected.');
                }
            }
            if ($write && $status !== 0 && $status !== ErrorStatus::UNDO_FAILED) {
                return new WriteRejectedException('FreeDSx SET rejected.');
            }
        }
        return $write ? new WriteUnconfirmedException('FreeDSx SET unconfirmed.', 0, $cause)
            : new InvalidResponseException('Invalid FreeDSx response.', 0, $cause);
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host];
    }
}
