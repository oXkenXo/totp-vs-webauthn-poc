// Checks the eye-region features with synthetic crops: stable when one side of the face gets darker,
// unrelated for different crops, and identical to research/evaluate.py (the fused group) and
// research/website_transform.py (all descriptors and the fitted transform).
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex } from '@noble/hashes/utils.js';

const { PERIOCULAR_CONFIG } = await import('../../resources/js/periocular/config.js');
const { createFeatureExtractor, describeCrop, fusedDescriptors, localContrastNormalize } = await import('../../resources/js/periocular/features.js');
const { parseTransform } = await import('../../resources/js/periocular/transform.js');

const { width: W, height: H } = PERIOCULAR_CONFIG.crop;

let seed = 11;
const rand = () => ((seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648);

/** A textured crop with values in [0.2, 0.8]. */
const texturedCrop = () => {
    const base = Float32Array.from({ length: W * H }, () => rand());
    return base.map((_, i) => {
        const x = i % W;
        const y = Math.floor(i / W);
        const smooth = (base[i] + base[y * W + Math.min(W - 1, x + 1)] + base[Math.min(H - 1, y + 1) * W + x]) / 3;
        return 0.2 + 0.6 * smooth;
    });
};

/** Light from the left: the right side of the crop gets up to 60% darker. */
const sideLit = (crop) => crop.map((v, i) => v * (1 - 0.6 * ((i % W) / (W - 1))));

const cosine = (a, b) => a.reduce((sum, v, i) => sum + v * b[i], 0);

/** What the original prototype did: downsample and normalise the whole crop at once. */
const globalOnly = (crop) => {
    const grid = Float32Array.from({ length: 48 * 24 }, (_, i) => {
        const x = (i % 48) * 2;
        const y = Math.floor(i / 48) * 2;
        return (crop[y * W + x] + crop[y * W + x + 1] + crop[(y + 1) * W + x] + crop[(y + 1) * W + x + 1]) / 4;
    });
    const mean = grid.reduce((a, b) => a + b, 0) / grid.length;
    const centred = grid.map((v) => v - mean);
    const norm = Math.hypot(...centred);
    return centred.map((v) => v / norm);
};

test('fused features stay stable under side lighting, unlike global normalisation', () => {
    const crop = texturedCrop();
    const lit = sideLit(crop);

    const fused = cosine(fusedDescriptors(crop), fusedDescriptors(lit));
    const baseline = cosine(globalOnly(crop), globalOnly(lit));

    assert.ok(fused > 0.85, `fused similarity ${fused.toFixed(3)}`);
    assert.ok(fused > baseline + 0.3, `fused ${fused.toFixed(3)} vs global-only ${baseline.toFixed(3)}`);
});

test('fused features of different crops are unrelated', () => {
    const similarity = cosine(fusedDescriptors(texturedCrop()), fusedDescriptors(texturedCrop()));

    assert.ok(Math.abs(similarity) < 0.2, `impostor similarity ${similarity.toFixed(3)}`);
});

const referenceCrop = Float32Array.from({ length: W * H }, (_, i) => (((i * 37) % 101) / 100) * 0.8 + 0.1);

test('fusion matches research/evaluate.py end to end', () => {
    const fused = fusedDescriptors(referenceCrop);

    assert.equal(fused.length, 4192);
    assert.ok(Math.abs(Math.hypot(...fused) - 1) < 1e-5);
    assert.ok(Math.abs(fused.reduce((s, v, i) => s + v * (i + 1), 0) - 247.4476) < 0.01);
    assert.ok(Math.abs(fused[0] + 0.037442) < 1e-5);
    assert.ok(Math.abs(fused[2304] + 0.013194) < 1e-5); // first value of the LBP part
    const { lcn, clahe, lbp } = PERIOCULAR_CONFIG.features.fusion;
    assert.ok(Math.abs(lcn + clahe + lbp - 1) < 1e-9, 'weights sum to 1');
});

const near = (actual, expected, tolerance, what) =>
    expected.forEach((v, i) => assert.ok(Math.abs(actual[i] - v) < tolerance, `${what} ${i}: ${actual[i]} vs ${v}`));

test('descriptors and transform match research/website_transform.py', async () => {
    const file = await readFile(new URL('../../public/models/periocular_transform.bin', import.meta.url));
    assert.equal(bytesToHex(sha256(file)), PERIOCULAR_CONFIG.transform.sha256, 'config.js names the file that is served');

    const described = describeCrop(referenceCrop);
    assert.equal(described.length, 11836);
    near(described.slice(4192), [0.01501272, 0.00801814, 0.02292516], 1e-5, 'texture');
    near(described.slice(4192 + 5664), [-0.00925097, 0.0195855, -0.00368649], 1e-5, 'edges');

    const transform = parseTransform(file.buffer.slice(file.byteOffset, file.byteOffset + file.byteLength));
    const extractor = createFeatureExtractor(transform);
    const features = await extractor.extract(referenceCrop);

    assert.equal(features.length, 512);
    assert.ok(Math.abs(Math.hypot(...features) - 1) < 1e-5);
    near(features, [-0.00750417, -0.01945533, 0.00750929, 0.0044197], 1e-4, 'feature');
});

test('the version changes with the transform, so a new one forces re-enrollment', () => {
    const { version } = createFeatureExtractor({ outputSize: 512 });

    assert.equal(version, `fusion-v2-whitened512-${PERIOCULAR_CONFIG.transform.sha256.slice(0, 16)}`);
    assert.ok(version.length <= 64, 'fits the model_version column');
});

test('the server accepts exactly this version', async () => {
    const { version } = createFeatureExtractor({ outputSize: 512 });
    const matcher = await readFile(new URL('../../app/Services/PeriocularMatcher.php', import.meta.url), 'utf8');

    assert.equal(matcher.match(/MODEL_VERSION = '([^']+)'/)[1], version);
});

test('a damaged transform file is refused', () => {
    assert.throws(() => parseTransform(new ArrayBuffer(64)), /rusak/);
});

test('local contrast normalisation matches the reference values used by research/evaluate.py', () => {
    const grid = Float32Array.from({ length: 6 * 4 }, (_, i) => ((i * 7) % 11) / 10);
    const out = localContrastNormalize(grid, 6, 4, { radius: 1, epsilon: 0.05, clip: 3 });

    // Printed by research/evaluate.py's local_contrast_normalize() for the same 4x6 grid.
    const reference = [
        -1.3655, 0.7691, -0.754, 1.3195, 0.2554, -0.3655, 1.1055, 0.0, -1.3976, 0.6732, -0.3252, -1.1055,
        0.6489, -0.6732, 1.3976, 0.3252, -0.6732, 1.3678, 0.3655, -1.3195, 0.754, -0.2554, -1.3195, 0.6039,
    ];

    out.forEach((v, i) => assert.ok(Math.abs(v - reference[i]) < 1e-3, `cell ${i}: ${v.toFixed(4)} vs ${reference[i]}`));
});
