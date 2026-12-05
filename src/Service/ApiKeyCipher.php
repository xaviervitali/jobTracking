<?php

namespace App\Service;

/**
 * Chiffre les clés API des utilisateurs avant de les stocker en base (libsodium secretbox).
 * La clé de chiffrement (APP_ENCRYPTION_KEY, 32 octets en base64) reste dans le .env.local
 * du serveur : une copie de la base seule ne permet pas de lire les clés.
 */
class ApiKeyCipher
{
    private ?string $key;

    public function __construct(?string $encryptionKey)
    {
        $encryptionKey = (string) $encryptionKey;
        $raw = $encryptionKey !== '' ? base64_decode($encryptionKey, true) : false;
        $this->key = ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) ? $raw : null;
    }

    public function isConfigured(): bool
    {
        return $this->key !== null;
    }

    public function encrypt(string $plain): string
    {
        $key = $this->requireKey();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }

    /** Null si le texte est illisible (clé de chiffrement changée, donnée abîmée). */
    public function decrypt(string $stored): ?string
    {
        $key = $this->requireKey();
        if (!str_starts_with($stored, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );

        return $plain === false ? null : $plain;
    }

    private function requireKey(): string
    {
        if ($this->key === null) {
            throw new \LogicException('APP_ENCRYPTION_KEY absente ou invalide (32 octets en base64 attendus).');
        }

        return $this->key;
    }
}
