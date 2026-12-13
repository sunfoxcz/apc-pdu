<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use SNMP;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpNativeClient;

final class NativeTransport
{
    private ?SNMP $session = null;
    private readonly SnmpNativeClient $legacy;
    private readonly int $timeoutMicros;

    public function __construct(
        private readonly Credentials $credentials,
        private readonly int $retries,
        private readonly int $maxOids,
        private readonly bool $baseline,
        int $timeoutSeconds = 1,
    ) {
        if (!extension_loaded('snmp')) {
            throw new CliError('The Native backend requires the PHP SNMP extension (ext-snmp).');
        }
        $this->timeoutMicros = $timeoutSeconds * 1_000_000;
        $this->legacy = new SnmpNativeClient($credentials->address, $this->timeoutMicros, $retries);
    }

    public function __invoke(Batch $batch): Reply
    {
        if ($this->baseline) {
            try {
                error_clear_last();
                $value = $this->legacy->getV3(
                    $batch->oids[0],
                    $this->credentials->user,
                    'authPriv',
                    'SHA',
                    $this->credentials->auth,
                    'AES',
                    $this->credentials->priv,
                );
                return new Reply(ReadStatus::Ok, [[$batch->oids[0], $value]]);
            } catch (PduException $e) {
                return new Reply(ReadStatus::fromDiagnostic($e->getMessage()));
            }
        }

        if ($this->session === null) {
            $this->session = new SNMP(
                SNMP::VERSION_3,
                $this->credentials->address,
                $this->credentials->user,
                $this->timeoutMicros,
                $this->retries,
            );
            $configured = $this->session->setSecurity(
                'authPriv',
                'SHA',
                $this->credentials->auth,
                'AES',
                $this->credentials->priv,
            );
            if (!$configured) {
                return new Reply(ReadStatus::Security);
            }
            $this->session->max_oids = $this->maxOids;
            $this->session->oid_output_format = SNMP_OID_OUTPUT_NUMERIC;
            $this->session->valueretrieval = SNMP_VALUE_OBJECT | SNMP_VALUE_PLAIN;
        }

        $unexpectedOid = false;
        set_error_handler(static function (int $severity, string $message) use (&$unexpectedOid): bool {
            $unexpectedOid = $unexpectedOid || str_contains($message, 'Could not find original OID name');
            return true;
        }, E_WARNING);
        try {
            $result = $this->session->get($batch->oids, true);
        } finally {
            restore_error_handler();
        }
        $bindings = [];
        if (is_array($result)) {
            foreach ($result as $oid => $value) {
                $raw = in_array($value->type, [0x80, 0x81, 0x82], true) ? null : (string) $value->value;
                $bindings[] = [(string) $oid, $raw];
            }
            return new Reply(
                ReadStatus::Ok,
                $bindings,
                anomalies: $unexpectedOid ? ['native-oid-rejected'] : [],
            );
        }
        if ($this->session->getErrno() === SNMP::ERRNO_TIMEOUT) {
            $this->session->close();
            $this->session = null;
            return new Reply(ReadStatus::Connection);
        }
        return new Reply(ReadStatus::fromDiagnostic($this->session->getError()));
    }
}
