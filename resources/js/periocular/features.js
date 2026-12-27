// Turns an eye-region crop into a feature vector, in the browser.
//
// Three groups of descriptors, each averaged with the same descriptors of the mirrored crop (evens
// out a slightly turned head), then one fitted matrix (transform.js) that keeps what differs between
// people. The first group is itself a fusion of three illumination-robust descriptors, each unit
// length and scaled by sqrt(weight) (weights in PERIOCULAR_CONFIG.features.fusion sum to 1):
// - LCN grid: low-resolution image with local contrast normalisation (light from one side).
// - CLAHE grid: contrast limited adaptive histogram equalisation, then the low-resolution image.
// - LBP: uniform Local Binary Pattern texture histograms of a lightly blurred crop (skin, lid and
//   brow texture; the blur keeps camera noise in a dark room from flipping the patterns).
// The other two: texture histograms at three scales, and histograms of edge directions.
// The version string is stored with each enrollment, so a change here forces re-enrollment.
// research/website_transform.py computes exactly the same features.

import { PERIOCULAR_CONFIG } from './config.js';
import { boxBlur3, clahe, edgeHistogram, lbpHistogram, textureHistogram } from './descriptors.js';
import { applyTransform, loadTransform } from './transform.js';

const l2Normalize = (vector) => {
    let norm = 0;

    for (const v of vector) {
        norm += v * v;
    }

    norm = Math.sqrt(norm) || 1;

    return vector.map((v) => v / norm);
};

/** Box-averages the crop down to the feature grid. */
function downsample(crop, width, height) {
    const { width: cropW, height: cropH } = PERIOCULAR_CONFIG.crop;
    const fx = cropW / width;
    const fy = cropH / height;
    const out = new Float32Array(width * height);

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            let sum = 0;

            for (let dy = 0; dy < fy; dy++) {
                for (let dx = 0; dx < fx; dx++) {
                    sum += crop[(y * fy + dy) * cropW + (x * fx + dx)];
                }
            }

            out[y * width + x] = sum / (fx * fy);
        }
    }

    return out;
}

/** Zero mean, unit variance over the whole vector. */
function standardize(values) {
    const mean = values.reduce((a, b) => a + b, 0) / values.length;
    const std = Math.sqrt(values.reduce((a, b) => a + (b - mean) ** 2, 0) / values.length) || 1;

    return values.map((v) => (v - mean) / std);
}

/**
 * Normalises every cell against the mean and spread of its (2r+1)x(2r+1) neighbourhood, using
 * summed-area tables. Windows are clipped at the border and divided by their real size.
 * Must stay identical to local_contrast_normalize() in research/evaluate.py.
 */
export function localContrastNormalize(grid, width, height, { radius, epsilon, clip }) {
    const stride = width + 1;
    const sum = new Float64Array(stride * (height + 1));
    const sumSq = new Float64Array(stride * (height + 1));

    for (let y = 0; y < height; y++) {
        let rowSum = 0;
        let rowSq = 0;

        for (let x = 0; x < width; x++) {
            const v = grid[y * width + x];
            rowSum += v;
            rowSq += v * v;
            sum[(y + 1) * stride + x + 1] = sum[y * stride + x + 1] + rowSum;
            sumSq[(y + 1) * stride + x + 1] = sumSq[y * stride + x + 1] + rowSq;
        }
    }

    const box = (table, x0, y0, x1, y1) =>
        table[(y1 + 1) * stride + x1 + 1] - table[y0 * stride + x1 + 1] - table[(y1 + 1) * stride + x0] + table[y0 * stride + x0];
    const out = new Float32Array(width * height);

    for (let y = 0; y < height; y++) {
        const y0 = Math.max(0, y - radius);
        const y1 = Math.min(height - 1, y + radius);

        for (let x = 0; x < width; x++) {
            const x0 = Math.max(0, x - radius);
            const x1 = Math.min(width - 1, x + radius);
            const n = (x1 - x0 + 1) * (y1 - y0 + 1);
            const mean = box(sum, x0, y0, x1, y1) / n;
            const variance = Math.max(box(sumSq, x0, y0, x1, y1) / n - mean * mean, 0);
            const value = (grid[y * width + x] - mean) / (Math.sqrt(variance) + epsilon);
            out[y * width + x] = Math.max(-clip, Math.min(clip, value));
        }
    }

    return out;
}

/** The three fused descriptors, each returning a unit-length vector. */
function fusionParts() {
    const { width: cropW, height: cropH } = PERIOCULAR_CONFIG.crop;
    const { grid, lcn, clahe: claheParams, lbp, fusion } = PERIOCULAR_CONFIG.features;
    const cells = grid.width * grid.height;

    return [
        {
            weight: fusion.lcn,
            dimension: cells,
            extract: (crop) => l2Normalize(standardize(localContrastNormalize(downsample(crop, grid.width, grid.height), grid.width, grid.height, lcn))),
        },
        {
            weight: fusion.clahe,
            dimension: cells,
            extract: (crop) => l2Normalize(standardize(downsample(clahe(crop, cropW, cropH, claheParams), grid.width, grid.height))),
        },
        {
            weight: fusion.lbp,
            dimension: lbpHistogram(new Float32Array(cropW * cropH), cropW, cropH, lbp).length,
            extract: (crop) => l2Normalize(standardize(lbpHistogram(boxBlur3(crop, cropW, cropH), cropW, cropH, lbp))),
        },
    ].filter((part) => part.weight > 0);
}

let cachedParts = null;

/** First descriptor group: the fusion of LCN grid, CLAHE grid and LBP. */
export function fusedDescriptors(crop) {
    const parts = (cachedParts ??= fusionParts());
    const total = parts.reduce((sum, part) => sum + part.weight, 0);
    const fused = new Float32Array(parts.reduce((sum, part) => sum + part.dimension, 0));
    let offset = 0;

    for (const part of parts) {
        const scale = Math.sqrt(part.weight / total);
        fused.set(part.extract(crop).map((v) => v * scale), offset);
        offset += part.dimension;
    }

    return fused;
}

/** Zero mean, unit length. */
function centre(values) {
    const mean = values.reduce((a, b) => a + b, 0) / values.length;

    return l2Normalize(Float64Array.from(values, (v) => v - mean));
}

function mirror(crop, width) {
    return crop.map((_, i) => crop[i - (i % width) + width - 1 - (i % width)]);
}

/** All descriptors of one crop, before the fitted transform. */
export function describeCrop(crop) {
    const { width, height } = PERIOCULAR_CONFIG.crop;
    const { texture, edges } = PERIOCULAR_CONFIG.features;
    const mirrored = mirror(crop, width);
    const groups = [
        fusedDescriptors,
        (image) => textureHistogram(image, width, height, texture),
        (image) => edgeHistogram(image, width, height, edges),
    ].map((describe) => {
        const original = centre(describe(crop));
        const reflected = centre(describe(mirrored));

        return l2Normalize(original.map((v, i) => v + reflected[i]));
    });
    const out = new Float32Array(groups.reduce((sum, group) => sum + group.length, 0));
    let offset = 0;

    for (const group of groups) {
        out.set(group, offset);
        offset += group.length;
    }

    return out;
}

export function createFeatureExtractor(transform) {
    return {
        // The transform was fitted on these exact descriptors, so its hash stands for all of them:
        // after changing a descriptor, export a new transform. The server tells enrollments apart by it.
        version: `fusion-v2-whitened${transform.outputSize}-${PERIOCULAR_CONFIG.transform.sha256.slice(0, 16)}`,
        dimension: transform.outputSize,
        async extract(crop) {
            return applyTransform(transform, describeCrop(crop));
        },
    };
}

let loading = null;

/** Downloads the transform once per page (3 MB); after a failure the next call tries again. */
export function loadFeatureExtractor() {
    loading ??= loadTransform()
        .then(createFeatureExtractor)
        .catch((error) => {
            loading = null;
            throw error;
        });

    return loading;
}
