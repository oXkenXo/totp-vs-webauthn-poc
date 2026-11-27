// Checks CLAHE and uniform-LBP against the reference values printed by research/evaluate.py,
// so the website and the research scripts compute exactly the same features.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { boxBlur3, clahe, lbpHistogram, LBP_BINS } = await import('../../resources/js/periocular/descriptors.js');

const W = 24;
const H = 12;
const image = Float32Array.from({ length: W * H }, (_, i) => ((i * 37) % 101) / 100);
const weightedSum = (values) => values.reduce((sum, v, i) => sum + v * (i + 1), 0);
const close = (actual, expected, tolerance, label) =>
    assert.ok(Math.abs(actual - expected) < tolerance, `${label}: ${actual} vs ${expected}`);

test('CLAHE matches research/evaluate.py', () => {
    const out = clahe(image, W, H, { tilesX: 2, tilesY: 2, clipLimit: 2 });

    close(out.reduce((a, b) => a + b, 0), 146.013961, 1e-3, 'sum');
    close(weightedSum(out), 21165.213216, 1e-1, 'weighted sum');
    close(out[0], 0.014648, 1e-5, 'pixel 0');
    close(out[5], 0.844618, 1e-5, 'pixel 5');
});

test('uniform LBP histogram matches research/evaluate.py', () => {
    const out = lbpHistogram(image, W, H, { cellsX: 2, cellsY: 2 });

    assert.equal(out.length, 2 * 2 * LBP_BINS);
    close(out.reduce((a, b) => a + b, 0), 0, 1e-5, 'sum (shared texture removed)');
    close(weightedSum(out), -2.660824, 1e-4, 'weighted sum');
    close(out.reduce((a, b) => a + Math.abs(b), 0), 0.223871, 1e-5, 'absolute sum');
});

test('3x3 blur matches research/evaluate.py', () => {
    const out = boxBlur3(image, W, H);

    close(out.reduce((a, b) => a + b, 0), 143.716667, 1e-3, 'sum');
    close(weightedSum(out), 20766.309722, 1e-1, 'weighted sum');
    close(out[0], 0.3325, 1e-5, 'corner pixel');
    close(out[30], 0.551111, 1e-5, 'interior pixel');
});

test('LBP codes ignore any brightness change that keeps the pixel order', () => {
    const brighter = image.map((v) => 0.1 + 0.8 * v);

    assert.deepEqual(lbpHistogram(brighter, W, H, { cellsX: 2, cellsY: 2 }), lbpHistogram(image, W, H, { cellsX: 2, cellsY: 2 }));
});
