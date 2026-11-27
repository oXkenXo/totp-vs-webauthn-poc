// Fuzzy extractor (fuzzy commitment over SimHash bits), in the browser.
//
// Two scans of the same eyes never give identical feature vectors. This turns them into the
// SAME secret anyway:
//
// 1. SimHash: each feature vector is projected onto fixed random hyperplanes; the sign of each
//    projection is one bit. Similar vectors give mostly identical bits.
// 2. Enrollment keeps only the most stable bits (largest margin across the enrollment frames).
// 3. Fuzzy commitment: a random secret is encoded with a repetition code and XOR-ed with those
//    bits. The result (the "commitment") is public helper data; on its own it reveals neither
//    the secret nor the bits.
// 4. Login: fresh bits XOR commitment = codeword with a few flipped bits. Soft-decision decoding
//    corrects them: in each repetition group every bit votes with the login's confidence in it
//    (|mean| / std of its projection over the login frames), so bits that sit right at the
//    boundary cannot outvote the clear ones. In simulation at the error rates seen in real
//    logins this cut the false reject rate from ~38% to ~8%, with no impostor accepted.
//
// The secret never leaves the browser. It is combined with the PIN in keys.js.

import { sha256 } from '@noble/hashes/sha2.js';
import { hmac } from '@noble/hashes/hmac.js';
import { bytesToHex, hexToBytes, randomBytes, utf8ToBytes } from '@noble/hashes/utils.js';
import { PERIOCULAR_CONFIG } from './config.js';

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
function gaussianStream(seed) {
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
 * one at a time instead of keeping the whole matrix (2048 x 4192 floats would be 34 MB). With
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
function makeTemplate(label, featureSamples, secretBitList) {
    const { scheme, projectionCount, secretBits, repetition, projectionSeed } = PERIOCULAR_CONFIG.fuzzyExtractor;
    const codeLength = secretBits * repetition;
    const { mean, std } = averageProjections(featureSamples, projectionSeed, projectionCount);

    // Keep the hyperplanes the eyes sit furthest from (relative to frame-to-frame jitter).
    const indices = mean
        .map((m, p) => ({ p, reliability: Math.abs(m) / (std[p] + 1e-6) }))
        .sort((a, b) => b.reliability - a.reliability)
        .slice(0, codeLength)
        .map(({ p }) => p)
        .sort((a, b) => a - b);

    const featureBits = indices.map((p) => (mean[p] > 0 ? 1 : 0));
    const codeword = secretBitList.flatMap((bit) => Array(repetition).fill(bit));

    return {
        label,
        scheme,
        projectionSeed,
        projectionCount,
        secretBits,
        repetition,
        indices,
        commitment: bytesToHex(packBits(codeword.map((bit, i) => bit ^ featureBits[i]))),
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
    const { projectionCount, secretBits, repetition } = PERIOCULAR_CONFIG.fuzzyExtractor;
    const codeLength = secretBits * repetition;

    if (codeLength > projectionCount) {
        throw new Error(`secretBits x repetition (${codeLength}) must not exceed projectionCount (${projectionCount}).`);
    }

    const secret = randomBytes(secretBits / 8);
    const secretBitList = unpackBits(secret, secretBits);
    const salt = randomBytes(16);

    return {
        secret,
        helper: {
            salt: bytesToHex(salt),
            check: checkValue(salt, secret),
            templates: conditions.map(({ label, features }) => makeTemplate(label, features, secretBitList)),
        },
        stats: { frames: conditions.reduce((n, c) => n + c.features.length, 0), keptBits: codeLength },
    };
}

/**
 * Adaptive enrollment: after a login unlocked `secret`, locks the same secret with the bits of the
 * login's own condition (e.g. a room with light from another direction), so later logins there
 * match closely. Only possible right after a successful unlock, because it needs the secret.
 */
export function addTemplate(secret, label, featureSamples) {
    const { secretBits } = PERIOCULAR_CONFIG.fuzzyExtractor;

    return makeTemplate(label, featureSamples, unpackBits(secret, secretBits));
}

/** Fingerprint of a template's content, signed together with it. Same as PeriocularTemplates::digest(). */
export function templateDigest(template) {
    return bytesToHex(sha256(utf8ToBytes(`${template.indices.join(',')}:${template.commitment}`)));
}

/** Soft-decision decoding of one template; returns the candidate secret and the bit errors seen. */
function decodeTemplate(projections, template) {
    const { secretBits, repetition, indices } = template;
    const codeLength = secretBits * repetition;
    const { mean, std } = projections;
    const confidence = indices.map((p) => Math.abs(mean[p]) / (std[p] + 1e-6));
    const commitment = unpackBits(hexToBytes(template.commitment), codeLength);
    const noisyCodeword = commitment.map((bit, i) => bit ^ (mean[indices[i]] > 0 ? 1 : 0));
    const secretBitList = [];
    let bitErrors = 0;

    for (let b = 0; b < secretBits; b++) {
        let vote = 0;

        for (let i = b * repetition; i < (b + 1) * repetition; i++) {
            vote += noisyCodeword[i] ? confidence[i] : -confidence[i];
        }

        const bit = vote > 0 ? 1 : 0;
        secretBitList.push(bit);

        for (let i = b * repetition; i < (b + 1) * repetition; i++) {
            bitErrors += noisyCodeword[i] !== bit ? 1 : 0;
        }
    }

    return { secret: packBits(secretBitList), bitErrors, codeLength };
}

/**
 * Login: tries every template and returns the secret from the first one whose result passes the
 * check value, or null when none does (eyes too different, or someone else).
 * @returns {{secret: ?Uint8Array, template: ?string, attempts: {label: string, bitErrors: number, codeLength: number}[]}}
 */
export function reproduce(featureSamples, helper) {
    const salt = hexToBytes(helper.salt);
    const projectionsBySetup = new Map();
    const attempts = [];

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

        const { secret, bitErrors, codeLength } = decodeTemplate(projectionsBySetup.get(setup), template);
        attempts.push({ label: template.label, bitErrors, codeLength });

        if (checkValue(salt, secret) === helper.check) {
            return { secret, template: template.label, attempts };
        }

        secret.fill(0);
    }

    return { secret: null, template: null, attempts };
}
