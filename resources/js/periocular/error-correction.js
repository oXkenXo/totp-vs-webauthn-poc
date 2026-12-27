// Error-correcting code of the fuzzy extractor: Reed-Solomon over Hadamard blocks, the combination
// Hao, Anderson and Daugman (2006) used for iris codes.
//
// 128-bit secret = 16 bytes -> Reed-Solomon -> 32 bytes -> each byte becomes a 128-bit Hadamard
// block -> 4096 bits. Decoding goes the other way: a block still gives the right byte with roughly
// a third of its bits wrong, and Reed-Solomon then repairs up to 8 wrong bytes. The repetition code
// used before could not do this: wrong bits come in clusters, and a cluster outvotes a small group.

export const DATA_BYTES = 16;
export const CODE_BYTES = 32;
export const BLOCK_BITS = 128;
export const CODE_LENGTH = CODE_BYTES * BLOCK_BITS;

const PARITY_BYTES = CODE_BYTES - DATA_BYTES;

// Arithmetic on bytes as elements of GF(256), through logarithm tables.
const EXP = new Uint8Array(510);
const LOG = new Uint8Array(256);

for (let i = 0, value = 1; i < 255; i++) {
    EXP[i] = EXP[i + 255] = value;
    LOG[value] = i;
    value = (value << 1) ^ (value & 128 ? 0x11d : 0);
}

const multiply = (a, b) => (a && b ? EXP[LOG[a] + LOG[b]] : 0);
const divide = (a, b) => (a ? EXP[LOG[a] + 255 - LOG[b]] : 0);

/** Value of a polynomial (lowest power first) at x. */
const evaluate = (polynomial, x) => polynomial.reduceRight((sum, coefficient) => multiply(sum, x) ^ coefficient, 0);

/** Product of (x - 2^i) for every parity byte, highest power first. */
const GENERATOR = Array.from({ length: PARITY_BYTES }).reduce((product, _, i) => {
    const next = [...product, 0];
    product.forEach((coefficient, j) => (next[j + 1] ^= multiply(coefficient, EXP[i])));

    return next;
}, [1]);

export function reedSolomonEncode(data) {
    const remainder = new Uint8Array(CODE_BYTES);
    remainder.set(data);

    for (let i = 0; i < DATA_BYTES; i++) {
        const factor = remainder[i];
        GENERATOR.forEach((coefficient, j) => (remainder[i + j] ^= multiply(coefficient, factor)));
    }

    const codeword = Uint8Array.from(remainder);
    codeword.set(data);

    return codeword;
}

const syndromes = (codeword) =>
    Array.from({ length: PARITY_BYTES }, (_, i) => codeword.reduce((sum, byte) => multiply(sum, EXP[i]) ^ byte, 0));

/** Returns the corrected codeword, or null when more than 8 bytes are wrong (almost always detected). */
export function reedSolomonDecode(received) {
    const syndrome = syndromes(received);

    if (syndrome.every((s) => s === 0)) {
        return Uint8Array.from(received);
    }

    // Berlekamp-Massey: the shortest polynomial whose roots mark the wrong positions.
    let locator = [1];
    let previous = [1];
    let errors = 0;
    let gap = 1;
    let previousDiscrepancy = 1;

    for (let n = 0; n < PARITY_BYTES; n++) {
        let discrepancy = syndrome[n];

        for (let i = 1; i <= errors; i++) {
            discrepancy ^= multiply(locator[i] ?? 0, syndrome[n - i]);
        }

        if (discrepancy === 0) {
            gap++;
            continue;
        }

        const factor = divide(discrepancy, previousDiscrepancy);
        const updated = Array.from(
            { length: Math.max(locator.length, previous.length + gap) },
            (_, i) => (locator[i] ?? 0) ^ multiply(factor, previous[i - gap] ?? 0),
        );

        if (2 * errors <= n) {
            previous = locator;
            previousDiscrepancy = discrepancy;
            errors = n + 1 - errors;
            gap = 1;
        } else {
            gap++;
        }

        locator = updated;
    }

    if (errors > PARITY_BYTES / 2) {
        return null;
    }

    // Forney: how much to change each wrong byte.
    const evaluator = Array.from({ length: PARITY_BYTES }, (_, i) =>
        syndrome.slice(0, i + 1).reduce((sum, s, j) => sum ^ multiply(s, locator[i - j] ?? 0), 0),
    );
    const derivative = locator.slice(1).map((coefficient, i) => (i % 2 === 0 ? coefficient : 0));
    const corrected = Uint8Array.from(received);
    let found = 0;

    for (let position = 0; position < CODE_BYTES; position++) {
        const power = CODE_BYTES - 1 - position;
        const inverse = EXP[(255 - power) % 255];

        if (evaluate(locator, inverse) === 0) {
            const slope = evaluate(derivative, inverse);

            if (slope === 0) {
                return null;
            }

            corrected[position] ^= multiply(EXP[power], divide(evaluate(evaluator, inverse), slope));
            found++;
        }
    }

    return found === errors && syndromes(corrected).every((s) => s === 0) ? corrected : null;
}

const parity = (value) => {
    value ^= value >> 4;
    value ^= value >> 2;

    return (value ^ (value >> 1)) & 1;
};

/** Spreads the secret's 16 bytes over 4096 bits. */
export function encodeSecret(secret) {
    const bits = new Uint8Array(CODE_LENGTH);

    // The low 7 bits of a byte choose one of 128 patterns, the highest bit inverts it.
    reedSolomonEncode(secret).forEach((byte, block) => {
        for (let i = 0; i < BLOCK_BITS; i++) {
            bits[block * BLOCK_BITS + i] = parity(byte & 127 & i) ^ (byte >> 7);
        }
    });

    return bits;
}

/**
 * Soft-decision decoding. `soft` has one number per code bit: positive for 0, negative for 1, and
 * larger the surer that bit is, so doubtful bits hardly count.
 * @returns {{secret: ?Uint8Array, codeword: Uint8Array}} `codeword` is the nearest valid one, or,
 *   when there are too many errors (secret null), the nearest block patterns.
 */
export function decodeSecret(soft) {
    const received = new Uint8Array(CODE_BYTES);
    const nearest = new Uint8Array(CODE_LENGTH);

    for (let block = 0; block < CODE_BYTES; block++) {
        const scores = Float64Array.from(soft.slice(block * BLOCK_BITS, (block + 1) * BLOCK_BITS));

        // Fast Hadamard transform: scores[p] becomes the agreement with pattern p.
        for (let half = 1; half < BLOCK_BITS; half *= 2) {
            for (let start = 0; start < BLOCK_BITS; start += 2 * half) {
                for (let i = start; i < start + half; i++) {
                    const a = scores[i];
                    const b = scores[i + half];
                    scores[i] = a + b;
                    scores[i + half] = a - b;
                }
            }
        }

        let best = 0;

        for (let pattern = 1; pattern < BLOCK_BITS; pattern++) {
            if (Math.abs(scores[pattern]) > Math.abs(scores[best])) {
                best = pattern;
            }
        }

        const inverted = scores[best] < 0 ? 1 : 0;
        received[block] = best | (inverted << 7);

        for (let i = 0; i < BLOCK_BITS; i++) {
            nearest[block * BLOCK_BITS + i] = parity(best & i) ^ inverted;
        }
    }

    const corrected = reedSolomonDecode(received);

    if (corrected === null) {
        return { secret: null, codeword: nearest };
    }

    const secret = corrected.slice(0, DATA_BYTES);

    return { secret, codeword: encodeSecret(secret) };
}
