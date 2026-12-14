<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use FreeDSx\Snmp\Module\Authentication\AuthenticationModule;
use FreeDSx\Snmp\Module\Privacy\AESPrivacyModule;
use FreeDSx\Snmp\Module\Privacy\DESPrivacyModule;
use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;
use Sunfox\ApcPdu\SnmpBackend;
use Throwable;

/** @internal */
final readonly class Security
{
    private SensitiveParameterValue $credentials;

    public function __construct(
        #[SensitiveParameter] string $principal,
        public int $version = 1,
        public string $level = 'noAuthNoPriv',
        public string $auth = 'SHA',
        public string $privacy = 'AES',
        #[SensitiveParameter] string $authPass = '',
        #[SensitiveParameter] string $privPass = '',
    ) {
        $this->credentials = new SensitiveParameterValue([$principal, $authPass, $privPass]);
    }

    public static function v3(
        SnmpBackend $backend,
        #[SensitiveParameter] string $username,
        #[SensitiveParameter] string $authPass,
        #[SensitiveParameter] string $privPass,
        string $auth,
        string $privacy,
    ): self {
        $auth = preg_replace('/^sha-(?=[0-9])/', 'sha', strtolower($auth));
        $privacy = strtolower($privacy);
        $auth = $auth === 'sha' ? 'sha1' : $auth;
        $privacy = match ($privacy) {
            'aes', 'aes-128' => 'aes128',
            'aes-192' => 'aes192',
            'aes-256' => 'aes256',
            default => $privacy,
        };
        if ($backend === SnmpBackend::FreeDsx) {
            $cipher = match ($privacy) {
                'aes128' => 'aes-128-cfb',
                'aes192', 'aes192blu' => 'aes-192-cfb',
                'aes256', 'aes256blu' => 'aes-256-cfb',
                'des' => 'des-cbc',
                default => $privacy,
            };
            $valid = in_array($auth, AuthenticationModule::supports(), true)
                && in_array($auth, hash_hmac_algos(), true)
                && ($privPass === '' || (function_exists('openssl_get_cipher_methods')
                    && in_array($cipher, openssl_get_cipher_methods(), true)))
                && in_array($privacy, [...AESPrivacyModule::supports(), ...DESPrivacyModule::supports()], true);
        } else {
            $auth = $auth === 'sha1' ? 'SHA' : strtoupper($auth);
            $privacy = $privacy === 'aes128' ? 'AES' : strtoupper($privacy);
            $valid = in_array($auth, ['MD5', 'SHA', 'SHA256', 'SHA512'], true)
                && in_array($privacy, ['DES', 'AES'], true);
        }
        if (!$valid) {
            throw new InvalidArgumentException("Unsupported SNMPv3 algorithm on $backend->name.");
        }
        $level = $privPass !== '' ? 'authPriv' : ($authPass !== '' ? 'authNoPriv' : 'noAuthNoPriv');
        return new self($username, 3, $level, $auth, $privacy, $authPass, $privPass);
    }

    /** @return array{string,string,string} */
    public function credentials(): array
    {
        return $this->credentials->getValue();
    }

    public function safeCause(#[SensitiveParameter] Throwable $error): ?Throwable
    {
        // Vendor exceptions can retain raw messages, options and complete response objects.
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if (
                array_column($cause->getTrace(), 'args')
                || $cause instanceof \FreeDSx\Snmp\Exception\SnmpRequestException
            ) {
                return null;
            }
            foreach ($this->credentials() as $secret) {
                if ($secret !== '' && str_contains($cause->getMessage(), $secret)) {
                    return null;
                }
            }
        }
        return $error;
    }
}
