// Fuzzy extractor (fuzzy commitment over SimHash bits), in the browser.
//
// Two scans of the same eyes never give identical feature vectors. This turns them into the
// SAME secret anyway:
//
// 1. SimHash: each feature vector is projected onto fixed random hyperplanes; the sign of each
//    projection is one bit. Similar vectors give mostly identical bits.
// 2. Enrollment keeps only the most stable bits (largest margin across the enrollment frames).
// 3. Fuzzy commitment: a random secret is encoded with an error-correcting code (see
//    error-correction.js) and XOR-ed with those bits. The result (the "commitment") is helper data.
// 4. Login: fresh bits XOR commitment = codeword with flipped bits. Soft-decision decoding corrects
//    them: every bit counts by how far the login's projection is from zero, so bits that sit right
//    at the boundary cannot outvote the clear ones.
// 5. An account with several templates (other light, other days) first tries each one; if none opens,
//    the evidence of all of them is added up. They lock the same secret, so every template votes on
//    the same code bits, and errors that differ from day to day cancel out.
//
// On LFW (news photos, one photo per login, enrollment from 5 photos) this rejects about 29% of
// owners and lets in about 0.08% of others; the previous version rejected 74.5% and let in 1.15%.
//
// The secret is never sent, though at enrollment the server could work it out from the projections
// (see packProjections). It is combined with the PIN in keys.js.

import { sha256 } from '@noble/hashes/sha2.js';
import { hmac } from '@noble/hashes/hmac.js';
import { bytesToHex, hexToBytes, randomBytes, utf8ToBytes } from '@noble/hashes/utils.js';
import { PERIOCULAR_CONFIG } from './config.js';
import { CODE_LENGTH, DATA_BYTES, decodeSecret, encodeSecret } from './error-correction.js';

/** Small deterministic PRNG so every browser builds the same hyperplanes from the seed. */
function mulberry32(seed) {
    let state = seed >>> 0;

    return () => {
        state = (state + 0x6d2b79f5) >>> 0;
        let t = state;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

/** Gaussian hyperplane values, always in the same order (Box-Muller gives them in cos/sin pairs). */
export function gaussianStream(seed) {
    const random = mulberry32(seed);
    let spare = null;

    return () => {
        if (spare !== null) {
            const value = spare;
            spare = null;

            return value;
        }

        // Box-Muller: Gaussian hyperplanes give an unbiased angle-preserving hash.
        const radius = Math.sqrt(-2 * Math.log(random() || 1e-12));
        const theta = 2 * Math.PI * random();
        spare = radius * Math.sin(theta);

        return radius * Math.cos(theta);
    };
}

/**
 * Mean and spread of several feature vectors' projections onto each hyperplane. Rows are generated
 * one at a time instead of keeping the whole matrix (8192 x 512 floats would be 16 MB). With
 * `onlyIndices`, rows that are not needed are still generated (to keep the sequence) but skipped.
 */
function averageProjections(featureSamples, seed, count, onlyIndices = null) {
    const dimension = featureSamples[0].length;
    const next = gaussianStream(seed);
    const row = new Float32Array(dimension);
    const wanted = onlyIndices ? new Set(onlyIndices) : null;
    const last = onlyIndices ? Math.max(...onlyIndices) : count - 1;
    const sums = new Float64Array(count);
    const squares = new Float64Array(count);

    for (let p = 0; p <= last; p++) {
        for (let d = 0; d < dimension; d++) {
            row[d] = next();
        }

        if (wanted && !wanted.has(p)) {
            continue;
        }

        for (const features of featureSamples) {
            let dot = 0;

            for (let d = 0; d < dimension; d++) {
                dot += row[d] * features[d];
            }

            sums[p] += dot;
            squares[p] += dot * dot;
        }
    }

    const n = featureSamples.length;
    const mean = Array.from(sums, (s) => s / n);
    const std = Array.from(squares, (sq, p) => Math.sqrt(Math.max(sq / n - mean[p] ** 2, 0)));

    return { mean, std };
}

/**
 * The eyes as the server compares them, once, with every other account: the average projection onto
 * each hyperplane, as base64 of little-endian 16-bit integers. See app/Services/PeriocularMatcher.php.
 */
export function packProjections(featureSamples) {
    const { projectionCount, projectionSeed } = PERIOCULAR_CONFIG.fuzzyExtractor;
    const { mean } = averageProjections(featureSamples, projectionSeed, projectionCount);
    const largest = mean.reduce((max, value) => Math.max(max, Math.abs(value)), 1e-12);
    const view = new DataView(new ArrayBuffer(2 * projectionCount));
    mean.forEach((value, i) => view.setInt16(2 * i, Math.round((value / largest) * 32767), true));

    return btoa(Array.from(new Uint8Array(view.buffer), (byte) => String.fromCharCode(byte)).join(''));
}

function packBits(bits) {
    const bytes = new Uint8Array(Math.ceil(bits.length / 8));
    bits.forEach((bit, i) => {
        if (bit) {
            bytes[i >> 3] |= 1 << (i & 7);
        }
    });

    return bytes;
}

const unpackBits = (bytes, length) => Array.from({ length }, (_, i) => (bytes[i >> 3] >> (i & 7)) & 1);

const checkValue = (salt, secret) => bytesToHex(hmac(sha256, salt, secret).slice(0, 16));

/** One template: the most stable bits of one condition (e.g. with glasses), locking the shared secret. */
function makeTemplate(label, featureSamples, secret) {
    const { scheme, projectionCount, projectionSeed } = PERIOCULAR_CONFIG.fuzzyExtractor;
    const { mean, std } = averageProjections(featureSamples, projectionSeed, projectionCount);

    // Keep the hyperplanes the eyes sit furthest from (relative to frame-to-frame jitter).
    const indices = mean
        .map((m, p) => ({ p, reliability: Math.abs(m) / (std[p] + 1e-6) }))
        .sort((a, b) => b.reliability - a.reliability)
        .slice(0, CODE_LENGTH)
        .map(({ p }) => p)
        .sort((a, b) => a - b);

    const codeword = Array.from(encodeSecret(secret));

    return {
        label,
        scheme,
        projectionSeed,
        projectionCount,
        secretBits: DATA_BYTES * 8,
        codeLength: CODE_LENGTH,
        indices,
        commitment: bytesToHex(packBits(codeword.map((bit, i) => bit ^ (mean[indices[i]] > 0 ? 1 : 0)))),
    };
}

/**
 * Registration: one random secret, locked separately by every condition the user enrolled in
 * (e.g. with and without glasses), so either can unlock the same key. Each template keeps the
 * bits that are most stable for that condition. Storing two commitments of the same secret
 * reveals where the two conditions' bits differ (not the secret); note this in the report.
 * @param {{label: string, features: Float32Array[]}[]} conditions
 * @returns {{secret: Uint8Array, helper: {salt: string, check: string, templates: object[]}, stats: object}}
 */
export function enroll(conditions) {
    const secret = randomBytes(DATA_BYTES);
    const salt = randomBytes(16);

    return {
        secret,
        helper: {
            salt: bytesToHex(salt),
            check: checkValue(salt, secret),
            templates: conditions.map(({ label, features }) => makeTemplate(label, features, secret)),
        },
        stats: { frames: conditions.reduce((n, c) => n + c.features.length, 0), keptBits: CODE_LENGTH },
    };
}

/**
 * Adaptive enrollment: after a login unlocked `secret`, locks the same secret with the bits of the
 * login's own condition (e.g. a room with light from another direction), so later logins there
 * match closely. Only possible right after a successful unlock, because it needs the secret.
 */
export function addTemplate(secret, label, featureSamples) {
    return makeTemplate(label, featureSamples, secret);
}

/** Fingerprint of a template's content, signed together with it. Same as PeriocularTemplates::digest(). */
export function templateDigest(template) {
    return bytesToHex(sha256(utf8ToBytes(`${template.indices.join(',')}:${template.commitment}`)));
}

/** Positive where commitment XOR login bit is 0; the size is the login's certainty about the bit. */
export function softBits(mean, { indices, commitment }) {
    const bits = unpackBits(hexToBytes(commitment), indices.length);

    return Float64Array.from(indices, (p, i) => (bits[i] ? mean[p] : -mean[p]));
}

/**
 * Decodes the soft bits of one template, or the sum over several. `bitErrors` is the distance to the
 * decoded codeword; when decoding fails (secret null) it is measured to the nearest block patterns,
 * which is lower than the real number of errors: about 40% instead of 50% for someone else.
 */
export function decodeSoftBits(soft) {
    const { secret, codeword } = decodeSecret(soft);
    const bitErrors = codeword.reduce((sum, bit, i) => sum + ((soft[i] < 0 ? 1 : 0) ^ bit), 0);

    return { secret, bitErrors, codeLength: soft.length };
}

/** Whether this is the secret that the helper data locks. */
const opensHelper = (secret, helper) => checkValue(hexToBytes(helper.salt), secret) === helper.check;

/** Label of the attempt that adds up all templates. */
export const COMBINED = 'combined';

/**
 * Login: tries every template, then all of them together, and returns the first secret that passes
 * the check value, or null when none does (eyes too different, or someone else).
 * @returns {{secret: ?Uint8Array, template: ?string, attempts: {label: string, bitErrors: number, codeLength: number}[]}}
 */
export function reproduce(featureSamples, helper) {
    const projectionsBySetup = new Map();
    const attempts = [];
    const softByTemplate = [];

    const attempt = (label, soft) => {
        const { secret, bitErrors, codeLength } = decodeSoftBits(soft);
        attempts.push({ label, bitErrors, codeLength });

        if (secret && opensHelper(secret, helper)) {
            return { secret, template: label, attempts };
        }

        secret?.fill(0);

        return null;
    };

    for (const template of helper.templates) {
        const setup = `${template.projectionSeed}:${template.projectionCount}`;

        // Templates share the hyperplanes, so project once onto every index any template uses.
        if (!projectionsBySetup.has(setup)) {
            const needed = [
                ...new Set(
                    helper.templates
                        .filter((t) => `${t.projectionSeed}:${t.projectionCount}` === setup)
                        .flatMap((t) => t.indices),
                ),
            ];
            projectionsBySetup.set(setup, averageProjections(featureSamples, template.projectionSeed, template.projectionCount, needed));
        }

        const soft = softBits(projectionsBySetup.get(setup).mean, template);
        const opened = attempt(template.label, soft);

        if (opened) {
            return opened;
        }

        softByTemplate.push(soft);
    }

    const combined =
        softByTemplate.length > 1
            ? attempt(COMBINED, softByTemplate[0].map((_, i) => softByTemplate.reduce((sum, soft) => sum + soft[i], 0)))
            : null;

    return combined ?? { secret: null, template: null, attempts };
}
