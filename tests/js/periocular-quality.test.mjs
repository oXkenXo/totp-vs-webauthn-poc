// Checks the frame quality measures used while capturing eye crops.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { captureWarning, keepSharpest, lightImbalance, placementProblem, sharpness, steady } = await import('../../resources/js/periocular/quality.js');
const { PERIOCULAR_CONFIG } = await import('../../resources/js/periocular/config.js');

// The same 4x6 grid as the reference values printed by research/periocular_crop.py.
const grid = Float32Array.from({ length: 24 }, (_, i) => ((i * 7) % 11) / 10);

test('sharpness and light imbalance match research/periocular_crop.py', () => {
    assert.ok(Math.abs(sharpness(grid, 6, 4) - 1.644844) < 1e-5);
    assert.ok(Math.abs(lightImbalance(grid, 6, 4) - 0.008547) < 1e-5);
});

test('a blurred crop scores lower sharpness than the original', () => {
    const w = 96;
    const h = 48;
    const crop = Float32Array.from({ length: w * h }, (_, i) => ((i % w) + Math.floor(i / w)) % 4 < 2 ? 0.8 : 0.2);
    const blurred = crop.map((v, i) => {
        const x = i % w;
        return x > 0 && x < w - 1 ? (crop[i - 1] + v + crop[i + 1]) / 3 : v;
    });

    assert.ok(sharpness(blurred, w, h) < sharpness(crop, w, h) * 0.6);
});

test('light from one side raises the imbalance, even light keeps it near zero', () => {
    const w = 96;
    const h = 48;
    const even = new Float32Array(w * h).fill(0.5);
    const sideLit = even.map((v, i) => v * (1 - 0.8 * ((i % w) / (w - 1))));

    assert.ok(lightImbalance(even, w, h) < 0.01);
    assert.ok(lightImbalance(sideLit, w, h) > 0.3);
});

test('placementProblem accepts a centred face at a normal distance and explains every other case', () => {
    const guide = PERIOCULAR_CONFIG.quality.guide;

    // Eye span 0.15-0.17 and a centred nose are what a real capture in this project measured.
    assert.equal(placementProblem({ eyeSpan: 0.16, offsetX: 0.02, offsetY: -0.03 }, guide), null);
    assert.match(placementProblem({ eyeSpan: 0.05, offsetX: 0, offsetY: 0 }, guide), /terlalu jauh/);
    assert.match(placementProblem({ eyeSpan: 0.4, offsetX: 0, offsetY: 0 }, guide), /terlalu dekat/);
    assert.match(placementProblem({ eyeSpan: 0.16, offsetX: 0.3, offsetY: 0 }, guide), /tengah oval/);
});

test('captureWarning names the most important thing to improve, and nothing in normal light', () => {
    const { warning, quality } = PERIOCULAR_CONFIG;
    const good = { faces: 1, frame: 0.45, eyes: 0.5, imbalance: 0.06, eyeSpan: 0.16 };
    const warn = (change) => captureWarning({ ...good, ...change }, warning);

    assert.equal(warn({}), null);
    assert.match(warn({ eyes: 0.12, frame: 0.1 }), /Cahaya kurang/);
    assert.match(warn({ eyes: 0.2, frame: 0.6 }), /dari belakangmu/);
    assert.match(warn({ eyes: 0.9, frame: 0.7 }), /silau/);
    assert.match(warn({ imbalance: 0.4 }), /satu sisi/);
    assert.match(warn({ eyeSpan: 0.09 }), /terlalu jauh/);
    assert.match(warn({ eyeSpan: 0.37 }), /terlalu dekat/);
    assert.match(warn({ eyes: null, imbalance: null, eyeSpan: 0.03 }), /terlalu jauh/);
    assert.match(captureWarning({ faces: 0, frame: 0.03 }, warning), /Terlalu gelap/);
    assert.match(captureWarning({ faces: 0, frame: 0.5 }, warning), /tidak terlihat/);
    assert.match(captureWarning({ faces: 2, frame: 0.5 }, warning), /lebih dari satu/);

    // The advice has to come before the scan refuses frames.
    assert.ok(warning.minBrightness > quality.minBrightness && warning.maxBrightness < quality.maxBrightness);
    assert.ok(warning.maxLightImbalance < quality.maxLightImbalance);
    assert.ok(warning.minEyeSpan > quality.guide.minEyeSpan && warning.maxEyeSpan < quality.guide.maxEyeSpan);
});

test('a warning appears and disappears only after agreeing checks', () => {
    const show = steady(2);

    assert.deepEqual(['dark', null, 'dark', 'dark', null, 'dark', null, null].map(show), [null, null, null, 'dark', 'dark', 'dark', 'dark', null]);
});

test('keepSharpest keeps the requested number of sharpest frames in their original order', () => {
    const candidates = [3, 9, 1, 7, 5, 8].map((s, i) => ({ id: i, sharpness: s }));
    const kept = keepSharpest(candidates, 3);

    assert.deepEqual(kept.map((c) => c.id), [1, 3, 5]);
    assert.equal(keepSharpest(candidates, 10).length, 6);
});
