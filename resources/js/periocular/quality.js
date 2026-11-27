// Frame quality measures for eye-region crops. Pure functions, so they run in tests without a camera.
// Must stay identical to sharpness() and light_imbalance() in research/periocular_crop.py.

/** Variance of the 4-neighbour Laplacian over interior pixels: higher means sharper (less motion blur). */
export function sharpness(crop, width, height) {
    let sum = 0;
    let sumSq = 0;
    let n = 0;

    for (let y = 1; y < height - 1; y++) {
        for (let x = 1; x < width - 1; x++) {
            const i = y * width + x;
            const laplacian = 4 * crop[i] - crop[i - 1] - crop[i + 1] - crop[i - width] - crop[i + width];
            sum += laplacian;
            sumSq += laplacian * laplacian;
            n++;
        }
    }

    const mean = sum / n;

    return sumSq / n - mean * mean;
}

/** |left - right| / (left + right) of the mean brightness of the two crop halves; 0 is even light. */
export function lightImbalance(crop, width, height) {
    const half = Math.floor(width / 2);
    let left = 0;
    let right = 0;

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            if (x < half) {
                left += crop[y * width + x];
            } else if (x >= width - half) {
                right += crop[y * width + x];
            }
        }
    }

    return left + right === 0 ? 0 : Math.abs(left - right) / (left + right);
}

/**
 * What is wrong with the face position relative to the oval guide, as a hint for the user, or null.
 * @param {{eyeSpan: number, offsetX: number, offsetY: number}} place From EyeCamera.placement().
 * @param {{minEyeSpan: number, maxEyeSpan: number, maxOffset: number}} guide PERIOCULAR_CONFIG.quality.guide.
 */
export function placementProblem(place, guide) {
    if (place.eyeSpan < guide.minEyeSpan) {
        return 'Wajah terlalu jauh. Maju sedikit sampai wajah memenuhi oval.';
    }

    if (place.eyeSpan > guide.maxEyeSpan) {
        return 'Wajah terlalu dekat. Mundur sedikit.';
    }

    if (Math.abs(place.offsetX) > guide.maxOffset || Math.abs(place.offsetY) > guide.maxOffset) {
        return 'Posisikan wajah di tengah oval.';
    }

    return null;
}

/**
 * Keeps the `count` sharpest candidates, in their original order.
 * @param {{crop: Float32Array, sharpness: number}[]} candidates
 */
export function keepSharpest(candidates, count) {
    const threshold = [...candidates].sort((a, b) => b.sharpness - a.sharpness)[Math.min(count, candidates.length) - 1]?.sharpness;
    const kept = [];

    for (const candidate of candidates) {
        if (kept.length < count && candidate.sharpness >= threshold) {
            kept.push(candidate);
        }
    }

    return kept;
}
