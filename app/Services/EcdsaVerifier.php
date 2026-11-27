<?php

namespace App\Services;

/**
 * Verifies ECDSA P-256 signatures made in the browser by the periocular authenticator.
 *
 * The browser sends the public key as an uncompressed point (hex "04" + X + Y) and the
 * signature in compact form (hex R + S, 64 bytes). OpenSSL expects a PEM public key and
 * a DER signature, so both are converted here.
 */
class EcdsaVerifier
{
    /** DER prefix of a SubjectPublicKeyInfo for an uncompressed P-256 (prime256v1) key. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public function isValidPublicKey(string $publicKeyHex): bool
    {
        return $this->loadPublicKey($publicKeyHex) !== null;
    }

    public function verify(string $message, string $signatureHex, string $publicKeyHex): bool
    {
        $publicKey = $this->loadPublicKey($publicKeyHex);

        if ($publicKey === null || ! preg_match('/^[0-9a-f]{128}$/', $signatureHex)) {
            return false;
        }

        $derSignature = $this->compactToDer(hex2bin($signatureHex));

        return openssl_verify($message, $derSignature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private function loadPublicKey(string $publicKeyHex): ?\OpenSSLAsymmetricKey
    {
        if (! preg_match('/^04[0-9a-f]{128}$/', $publicKeyHex)) {
            return null;
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode(hex2bin(self::P256_SPKI_PREFIX.$publicKeyHex)), 64, "\n")
            ."-----END PUBLIC KEY-----\n";

        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            while (openssl_error_string() !== false) {
                // Drain OpenSSL's error queue so a bad key does not leak errors into later calls.
            }

            return null;
        }

        return $key;
    }

    private function compactToDer(string $compactSignature): string
    {
        $r = $this->derInteger(substr($compactSignature, 0, 32));
        $s = $this->derInteger(substr($compactSignature, 32, 32));

        return "\x30".chr(strlen($r) + strlen($s)).$r.$s;
    }

    private function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");

        if ($bytes === '' || ord($bytes[0]) >= 0x80) {
            $bytes = "\x00".$bytes;
        }

        return "\x02".chr(strlen($bytes)).$bytes;
    }
}
