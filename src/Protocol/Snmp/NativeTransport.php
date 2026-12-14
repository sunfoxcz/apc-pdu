<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Closure;
use SensitiveParameter;
use SensitiveParameterValue;
use SNMP;
use Sunfox\ApcPdu\AccessDeniedException;
use Sunfox\ApcPdu\AuthenticationException;
use Sunfox\ApcPdu\ConnectionException;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\TooBigException;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\WriteRejectedException;
use Sunfox\ApcPdu\WriteUnconfirmedException;
use Throwable;

/** @internal One session per client. The extension must never retry SET. */
final class NativeTransport implements Transport
{
    private ?SensitiveParameterValue $session = null;

    /** @param null|Closure(int,string,string,int,int): SNMP $factory */
    public function __construct(
        private readonly string $host,
        #[SensitiveParameter] private readonly Security $security,
        private readonly int $timeout,
        private readonly ?Closure $factory = null,
    ) {
    }

    private function connect(): SNMP
    {
        [$principal, $auth, $priv] = $this->security->credentials();
        $version = $this->security->version === 3 ? SNMP::VERSION_3 : SNMP::VERSION_1;
        $session = $this->factory === null
            ? new SNMP($version, $this->host, $principal, $this->timeout, 0)
            : ($this->factory)($version, $this->host, $principal, $this->timeout, 0);
        if (
            $version === SNMP::VERSION_3 && !$session->setSecurity(
                $this->security->level,
                $this->security->auth,
                $auth,
                $this->security->privacy,
                $priv,
            )
        ) {
            throw new PduException('Cannot configure Native SNMPv3 security.');
        }
        $session->oid_output_format = SNMP_OID_OUTPUT_NUMERIC;
        $session->valueretrieval = SNMP_VALUE_OBJECT | SNMP_VALUE_PLAIN;
        return $session;
    }

    public function lastRequests(): array
    {
        return [null, null];
    }

    public function get(
        array $oids,
        array $roots,
        int $rows,
        int $maxOids,
        ?\Closure $beforeSend = null,
    ): array {
        $result = $this->request($oids, $maxOids, beforeSend: $beforeSend);
        $bindings = [];
        foreach ($result as $oid => $value) {
            $raw = match ($value->type) {
                0x80, 0x81, 0x82 => null,
                SNMP_OCTET_STR => (string) $value->value,
                SNMP_INTEGER, 0x41, SNMP_UNSIGNED, SNMP_COUNTER64 =>
                    filter_var($value->value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
                    ?? new InvalidResponseException("Invalid integer at $oid."),
                default => new InvalidResponseException("Unexpected SNMP type at $oid."),
            };
            $bindings[] = [(string) $oid, $raw];
        }
        return $bindings;
    }

    public function set(string $oid, int|string $value): void
    {
        $this->request([$oid], 24, $value);
    }

    private function request(
        array $oids,
        int $limit,
        int|string|null $value = null,
        ?Closure $beforeSend = null,
    ): array {
        $warning = '';
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning .= ' ' . $message;
            return true;
        }, E_WARNING);
        $write = $value !== null;
        try {
            $session = ($this->session ??= new SensitiveParameterValue($this->connect()))->getValue();
            $session->max_oids = $limit;
            $beforeSend?->__invoke();
            $result = $write
                ? $session->set($oids[0], is_int($value) ? 'i' : 's', (string) $value)
                : $session->get($oids);
            if ($write && $result === true) {
                return [];
            }
            if (is_array($result) && $session->getErrno() === 0) {
                return $result;
            }
            $diagnostic = $warning . ' ' . $session->getError();
            $failure = match (true) {
                $session->getErrno() === SNMP::ERRNO_TIMEOUT => new TimeoutException('Native timeout.'),
                (bool) preg_match('/authentication failure|unknown user|wrong digest|decryption error/i', $diagnostic)
                    => new AuthenticationException('SNMPv3 authentication failed.'),
                (bool) preg_match('/noAccess|authorizationError|access denied/i', $diagnostic)
                    => new AccessDeniedException('SNMP access denied.'),
                (bool) preg_match('/tooBig|too big/i', $diagnostic)
                    => new TooBigException('Native response too big.'),
                $write && preg_match('/wrong|badValue|notWritable|readOnly|inconsistent|noCreation/i', $diagnostic)
                    => new WriteRejectedException('Native SET rejected.'),
                (bool) preg_match('/connection|unreachable|socket|network/i', $diagnostic)
                    => new ConnectionException('Native connection lost.'),
                default => null,
            };
            if ($failure === null) {
                if (is_array($result) && $result !== []) {
                    return $result;
                }
                throw new InvalidResponseException('Native request failed.');
            }
            if ($failure instanceof TimeoutException || $failure instanceof ConnectionException) {
                $this->session = null;
                $session->close();
            }
            throw $failure;
        } catch (PduException $failure) {
            throw $failure;
        } catch (\ValueError) {
            $this->session = null;
            throw new \InvalidArgumentException('Invalid Native SNMP session or algorithm configuration.');
        } catch (Throwable $failure) {
            $this->session = null;
            $cause = $this->security->safeCause($failure);
            throw $write ? new WriteUnconfirmedException('Native SET failed.', 0, $cause)
                : new ConnectionException('Cannot use Native session.', 0, $cause);
        } finally {
            restore_error_handler();
        }
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host];
    }
}
