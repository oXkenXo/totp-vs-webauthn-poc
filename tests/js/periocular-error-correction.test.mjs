// Checks the Reed-Solomon + Hadamard code: every repairable error is repaired, hopeless input is refused.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { CODE_BYTES, CODE_LENGTH, DATA_BYTES, decodeSecret, encodeSecret, reedSolomonDecode, reedSolomonEncode } = await import(
    '../../resources/js/periocular/error-correction.js'
);

let seed = 3;
const rand = () => ((seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648);
const randomBytes = (count) => Uint8Array.from({ length: count }, () => Math.floor(rand() * 256));
const shuffled = (count) =>
    Array.from({ length: count }, (_, i) => ({ i, key: rand() })).sort((a, b) => a.key - b.key).map(({ i }) => i);

test('Reed-Solomon repairs any 8 wrong bytes and leaves the data readable', () => {
    for (let round = 0; round < 300; round++) {
        const data = randomBytes(DATA_BYTES);
        const codeword = reedSolomonEncode(data);
        assert.deepEqual(codeword.slice(0, DATA_BYTES), data);

        const received = Uint8Array.from(codeword);
        shuffled(CODE_BYTES).slice(0, round % 9).forEach((i) => (received[i] ^= 1 + Math.floor(rand() * 255)));
        assert.deepEqual(reedSolomonDecode(received), codeword, `${round % 9} wrong bytes`);
    }
});

test('Reed-Solomon refuses unrelated bytes', () => {
    const accepted = Array.from({ length: 300 }, () => reedSolomonDecode(randomBytes(CODE_BYTES))).filter(Boolean);
    assert.equal(accepted.length, 0);
});

test('a secret survives 25% wrong bits, but not 50%', () => {
    const secret = randomBytes(DATA_BYTES);
    const codeword = encodeSecret(secret);
    const receive = (errorRate) => Float64Array.from(codeword, (bit) => ((rand() < errorRate ? 1 : 0) ^ bit ? -1 : 1));

    assert.equal(codeword.length, CODE_LENGTH);

    for (let round = 0; round < 20; round++) {
        assert.deepEqual(decodeSecret(receive(0.25)).secret, secret);
        assert.notDeepEqual(decodeSecret(receive(0.5)).secret, secret);
    }
});
