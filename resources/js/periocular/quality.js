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

/** Mean brightness of a grayscale image, from 0 (black) to 1. */
export function meanBrightness(gray) {
    return gray.reduce((a, b) => a + b, 0) / gray.length;
}

/**
 * What is wrong with the light on the face, or null.
 * @param {{frame: number, eyes: ?number, imbalance: ?number}} seen see captureWarning()
 */
export function lightProblem({ frame, eyes, imbalance }, limits) {
    // Too far away to crop the eyes, so nothing was measured.
    if (eyes === null) {
        return null;
    }

    if (frame - eyes > limits.backlight) {
        return 'Cahaya datang dari belakangmu. Berbalik menghadap lampu atau jendela.';
    }

    if (eyes < limits.minBrightness) {
        return 'Cahaya kurang. Nyalakan lampu atau menghadap ke jendela.';
    }

    if (eyes > limits.maxBrightness) {
        return 'Terlalu silau. Jauhi lampu yang langsung mengenai wajah.';
    }

    return imbalance > limits.maxLightImbalance ? 'Cahaya hanya dari satu sisi. Hadapkan wajah ke sumber cahaya.' : null;
}

/**
 * What the user should improve now, most important first, or null.
 * @param {{faces: number, frame: number, eyes?: ?number, imbalance?: ?number, eyeSpan?: number}} seen frame and eyes are
 *   mean brightnesses; eyes and imbalance are null when the face is too far away to crop the eyes
 * @param {typeof import('./config.js').PERIOCULAR_CONFIG.warning} limits
 */
export function captureWarning({ faces, frame, eyes = null, imbalance = null, eyeSpan = 0 }, limits) {
    if (faces > 1) {
        return 'Ada lebih dari satu wajah. Pastikan hanya kamu di depan kamera.';
    }

    if (faces === 0) {
        return frame < limits.minBrightness
            ? 'Terlalu gelap, wajah tidak terlihat. Nyalakan lampu di depanmu.'
            : 'Wajah tidak terlihat. Masukkan wajah ke dalam oval.';
    }

    const light = lightProblem({ frame, eyes, imbalance }, limits);

    if (light) {
        return light;
    }

    if (eyeSpan < limits.minEyeSpan) {
        return 'Wajah terlalu jauh. Maju sedikit.';
    }

    return eyeSpan > limits.maxEyeSpan ? 'Wajah terlalu dekat. Mundur sedikit.' : null;
}

/** Repeats a value only after it was seen `checks` times in a row, so a message does not flicker. */
export function steady(checks) {
    let shown = null;
    let candidate = null;
    let count = 0;

    return (value) => {
        count = value === candidate ? count + 1 : 1;
        candidate = value;

        if (count >= checks) {
            shown = value;
        }

        return shown;
    };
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
