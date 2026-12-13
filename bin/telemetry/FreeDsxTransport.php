<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Closure;
use FreeDSx\Snmp\Exception\ConnectionException;
use FreeDSx\Snmp\Exception\SnmpRequestException;
use FreeDSx\Snmp\Message\ErrorStatus;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\Response\ReportResponse;
use FreeDSx\Snmp\SnmpClient;
use FreeDSx\Socket\Exception\PartialMessageException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient\LenientSecurityModelModuleFactory;

final class FreeDsxTransport
{
    /** @var Closure(): array{SnmpClient, ?ObservedProtocol} */
    private readonly Closure $connect;
    /** @var array{SnmpClient, ?ObservedProtocol}|null */
    private ?array $session = null;

    /** @param Closure(): array{SnmpClient, ?ObservedProtocol} $connect */
    public function __construct(Closure $connect, private readonly bool $reuse)
    {
        $this->connect = $connect;
    }

    public static function create(Credentials $credentials, bool $reuse, int $timeoutSeconds = 1): self
    {
        if (!class_exists(SnmpClient::class)) {
            throw new CliError('The FreeDSx backend requires the freedsx/snmp package.');
        }
        return new self(static function () use ($credentials, $timeoutSeconds): array {
            $options = [
                'host' => $credentials->address, 'version' => 3, 'timeout_read' => $timeoutSeconds,
                'user' => $credentials->user, 'use_auth' => true, 'use_priv' => true,
                'auth_mech' => 'sha1', 'auth_pwd' => $credentials->auth,
                'priv_mech' => 'aes128', 'priv_pwd' => $credentials->priv,
            ];
            $handler = new ObservedProtocol($options, securityModelFactory: new LenientSecurityModelModuleFactory());
            $options['_protocol_handler'] = $handler;
            return [new SnmpClient($options), $handler];
        }, $reuse);
    }

    public function __invoke(Batch $batch): Reply
    {
        [$client, $handler] = $this->session ??= ($this->connect)();
        $sends = $handler?->dataSends ?? 0;
        $discovery = $handler?->discoverySends ?? 0;
        $bindings = $anomalies = [];
        try {
            $answer = $batch->roots === []
                ? $client->get(...$batch->oids)
                : $client->getBulk($batch->repetitions, 0, ...$batch->roots);
            foreach ($answer->toArray() as $oid) {
                $bindings[] = [$oid->getOid(), self::value($oid)];
            }
            $status = ReadStatus::Ok;
        } catch (ConnectionException $error) {
            if ($error->getPrevious()?->getPrevious() instanceof PartialMessageException) {
                $anomalies[] = 'freedsx-incomplete-datagram';
            }
            $status = ReadStatus::Connection;
        } catch (SnmpRequestException $e) {
            $status = match (true) {
                $e->getCode() === ErrorStatus::TOO_BIG => ReadStatus::TooBig,
                $e->getCode() === ErrorStatus::AUTHORIZATION_ERROR,
                $e->getResponse() instanceof ReportResponse => ReadStatus::Security,
                default => ReadStatus::fromDiagnostic($e->getMessage()),
            };
        }
        if (!$this->reuse || in_array($status, [ReadStatus::Connection, ReadStatus::Security], true)) {
            $client->close();
            $this->session = null;
        }
        return new Reply(
            $status,
            $bindings,
            $handler === null ? null : $handler->dataSends - $sends,
            $handler === null ? null : $handler->discoverySends - $discovery,
            $anomalies,
        );
    }

    private static function value(Oid $oid): ?string
    {
        $value = $oid->getValue();
        return $value === null ? null : (string) $value;
    }
}
