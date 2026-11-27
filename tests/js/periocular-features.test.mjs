// Checks the fused eye-region features (LCN + CLAHE + LBP) with synthetic crops: stable when one side
// of the face gets darker, unrelated for different crops, and identical to research/evaluate.py.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { PERIOCULAR_CONFIG } = await import('../../resources/js/periocular/config.js');
const { createFeatureExtractor, localContrastNormalize } = await import('../../resources/js/periocular/features.js');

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

test('fused features stay stable under side lighting, unlike global normalisation', async () => {
    const crop = texturedCrop();
    const lit = sideLit(crop);
    const extractor = createFeatureExtractor();

    const fused = cosine(await extractor.extract(crop), await extractor.extract(lit));
    const baseline = cosine(globalOnly(crop), globalOnly(lit));

    assert.ok(fused > 0.85, `fused similarity ${fused.toFixed(3)}`);
    assert.ok(fused > baseline + 0.3, `fused ${fused.toFixed(3)} vs global-only ${baseline.toFixed(3)}`);
});

test('fused features of different crops are unrelated', async () => {
    const extractor = createFeatureExtractor();
    const similarity = cosine(await extractor.extract(texturedCrop()), await extractor.extract(texturedCrop()));

    assert.ok(Math.abs(similarity) < 0.2, `impostor similarity ${similarity.toFixed(3)}`);
});

test('fusion matches research/evaluate.py end to end', async () => {
    const crop = Float32Array.from({ length: W * H }, (_, i) => (((i * 37) % 101) / 100) * 0.8 + 0.1);
    const fused = await createFeatureExtractor().extract(crop);

    assert.equal(fused.length, 4192);
    assert.ok(Math.abs(Math.hypot(...fused) - 1) < 1e-5);
    assert.ok(Math.abs(fused.reduce((s, v, i) => s + v * (i + 1), 0) - 247.4476) < 0.01);
    assert.ok(Math.abs(fused[0] + 0.037442) < 1e-5);
    assert.ok(Math.abs(fused[2304] + 0.013194) < 1e-5); // first value of the LBP part
});

test('the version names every parameter, so changing one forces re-enrollment', () => {
    const { version } = createFeatureExtractor();
    const { fusion } = PERIOCULAR_CONFIG.features;

    assert.equal(version, 'fusion-v1-lcn50-clahe20-lbpb30-g48x24-r3-t4x2-c8x4');
    assert.ok(version.length <= 64, 'fits the model_version column');
    assert.ok(Math.abs(fusion.lcn + fusion.clahe + fusion.lbp - 1) < 1e-9, 'weights sum to 1');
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
