// ECDSA P-256 key derivation and signing, in the browser.
//
// The private key is computed from the fuzzy extractor's secret plus the user's PIN, used for
// exactly one signature, then overwritten. It is never stored or sent anywhere.
// JavaScript cannot guarantee that no copy remains in browser memory; overwriting is best effort.

import { p256 } from '@noble/curves/nist.js';
import { hkdf } from '@noble/hashes/hkdf.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, hexToBytes, utf8ToBytes } from '@noble/hashes/utils.js';

const CURVE_ORDER = p256.Point.CURVE().n;

/** The exact text that gets signed. Must match PeriocularChallenge::message() on the server. */
export function buildMessage(purpose, challenge) {
    return ['igracias-periocular-v1', purpose, window.location.origin, challenge].join('|');
}

/**
 * @param {Uint8Array} secret Output of the fuzzy extractor.
 * @param {string} pin Known only to the user; never sent to the server.
 * @param {string} saltHex Helper data salt, so the same eyes + PIN give different keys per enrollment.
 * @returns {{privateKey: Uint8Array, publicKeyHex: string}}
 */
export function deriveKeyPair(secret, pin, saltHex) {
    const pinBytes = utf8ToBytes(pin);
    const material = new Uint8Array(secret.length + pinBytes.length);
    material.set(secret);
    material.set(pinBytes, secret.length);

    // 48 bytes then reduce modulo the curve order: the standard way to get an unbiased scalar.
    const okm = hkdf(sha256, material, hexToBytes(saltHex), utf8ToBytes('igracias-periocular-ecdsa-p256-v1'), 48);
    const scalar = (BigInt(`0x${bytesToHex(okm)}`) % (CURVE_ORDER - 1n)) + 1n;
    const privateKey = hexToBytes(scalar.toString(16).padStart(64, '0'));
    const publicKeyHex = bytesToHex(p256.getPublicKey(privateKey, false));

    wipe(material, pinBytes, okm);

    return { privateKey, publicKeyHex };
}

/** Signs the message (SHA-256 is applied by the signer). Returns compact R||S as hex. */
export function signMessage(message, privateKey) {
    return bytesToHex(p256.sign(utf8ToBytes(message), privateKey));
}

export function wipe(...arrays) {
    for (const array of arrays) {
        array?.fill?.(0);
    }
}
