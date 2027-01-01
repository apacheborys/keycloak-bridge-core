<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use InvalidArgumentException;
use RuntimeException;

/**
 * Encrypts a forward's password while it waits in the app's database (keycloak-cluster TDD-010 §4.4), with sodium's
 * secretbox and a key derived from the app's secret. A store that has its own encryption (Laravel's encrypted jobs)
 * does not need it.
 */
final readonly class PasswordSealer
{
    private const string PREFIX = 'v1:';

    private string $key;

    public function __construct(#[\SensitiveParameter] string $secret)
    {
        if (strlen($secret) < 16) {
            throw new InvalidArgumentException('The secret of the password sealer must be at least 16 bytes long.');
        }

        $this->key = sodium_crypto_generichash(
            'keycloak-bridge password forward',
            $secret,
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        );
    }

    public function seal(#[\SensitiveParameter] string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . sodium_bin2base64(
            $nonce . sodium_crypto_secretbox($plain, $nonce, $this->key),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
    }

    /**
     * @throws RuntimeException when the value was not sealed with this secret, or was changed
     */
    public function open(string $sealed): string
    {
        if (!str_starts_with($sealed, self::PREFIX)) {
            throw new RuntimeException('Not a sealed password forward.');
        }

        try {
            $raw = sodium_base642bin(substr($sealed, strlen(self::PREFIX)), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException $e) {
            throw new RuntimeException('Not a sealed password forward.', previous: $e);
        }

        $plain = strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
            ? sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key,
            )
            : false;
        if ($plain === false) {
            throw new RuntimeException('The password forward does not open with this secret.');
        }

        return $plain;
    }
}
