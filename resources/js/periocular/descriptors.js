// Classic illumination-robust image descriptors for eye-region crops. Pure functions, so they run in
// tests without a camera. Must stay identical to clahe() and lbp_histogram() in research/evaluate.py.

const LEVELS = 256;

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

/**
 * Contrast Limited Adaptive Histogram Equalisation. Each tile gets its own equalisation curve,
 * with histogram peaks clipped at clipLimit x (tile area / 256) and the excess spread evenly; pixels
 * blend the curves of the four nearest tiles. Width and height must be multiples of the tile counts.
 * @returns {Float32Array} values in [0, 1]
 */
export function clahe(image, width, height, { tilesX, tilesY, clipLimit }) {
    const tileW = width / tilesX;
    const tileH = height / tilesY;
    const area = tileW * tileH;
    const limit = Math.max(1, (clipLimit * area) / LEVELS);
    const levels = Uint8Array.from(image, (v) => clamp(Math.floor(v * LEVELS), 0, LEVELS - 1));
    const curves = [];

    for (let ty = 0; ty < tilesY; ty++) {
        for (let tx = 0; tx < tilesX; tx++) {
            const histogram = new Float64Array(LEVELS);

            for (let y = ty * tileH; y < (ty + 1) * tileH; y++) {
                for (let x = tx * tileW; x < (tx + 1) * tileW; x++) {
                    histogram[levels[y * width + x]]++;
                }
            }

            let excess = 0;

            for (let b = 0; b < LEVELS; b++) {
                if (histogram[b] > limit) {
                    excess += histogram[b] - limit;
                    histogram[b] = limit;
                }
            }

            const curve = new Float64Array(LEVELS);
            let cumulative = 0;

            for (let b = 0; b < LEVELS; b++) {
                cumulative += histogram[b] + excess / LEVELS;
                curve[b] = cumulative / area;
            }

            curves.push(curve);
        }
    }

    const out = new Float32Array(width * height);

    for (let y = 0; y < height; y++) {
        const fy = (y + 0.5) / tileH - 0.5;
        const y0 = Math.floor(fy);
        const ay = clamp(fy - y0, 0, 1);
        const ty0 = clamp(y0, 0, tilesY - 1);
        const ty1 = clamp(y0 + 1, 0, tilesY - 1);

        for (let x = 0; x < width; x++) {
            const fx = (x + 0.5) / tileW - 0.5;
            const x0 = Math.floor(fx);
            const ax = clamp(fx - x0, 0, 1);
            const tx0 = clamp(x0, 0, tilesX - 1);
            const tx1 = clamp(x0 + 1, 0, tilesX - 1);
            const v = levels[y * width + x];
            const at = (ty, tx) => curves[ty * tilesX + tx][v];

            out[y * width + x] =
                (1 - ay) * ((1 - ax) * at(ty0, tx0) + ax * at(ty0, tx1)) + ay * ((1 - ax) * at(ty1, tx0) + ax * at(ty1, tx1));
        }
    }

    return out;
}

/** 3x3 mean filter; windows are clipped at the border and divided by their real size. */
export function boxBlur3(image, width, height) {
    const out = new Float32Array(width * height);

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            let sum = 0;
            let n = 0;

            for (let yy = Math.max(0, y - 1); yy <= Math.min(height - 1, y + 1); yy++) {
                for (let xx = Math.max(0, x - 1); xx <= Math.min(width - 1, x + 1); xx++) {
                    sum += image[yy * width + xx];
                    n++;
                }
            }

            out[y * width + x] = sum / n;
        }
    }

    return out;
}

// Neighbours of the 3x3 LBP operator, clockwise from the top-left; bit i is neighbour i.
const LBP_OFFSETS = [[-1, -1], [0, -1], [1, -1], [1, 0], [1, 1], [0, 1], [-1, 1], [-1, 0]];

// "Uniform" patterns (at most two 0/1 transitions around the circle) get their own bin, 58 in
// total; every other pattern shares bin 58.
export const LBP_BINS = 59;
const UNIFORM_BIN = (() => {
    const map = new Uint8Array(256);
    let next = 0;

    for (let code = 0; code < 256; code++) {
        let transitions = 0;

        for (let bit = 0; bit < 8; bit++) {
            transitions += ((code >> bit) & 1) !== ((code >> ((bit + 1) % 8)) & 1) ? 1 : 0;
        }

        map[code] = transitions <= 2 ? next++ : LBP_BINS - 1;
    }

    return map;
})();

/**
 * Uniform Local Binary Pattern histograms over a grid of cells (Park et al. style periocular
 * texture). Each bit only records whether a neighbour is at least as bright as the centre, so any
 * brightness or contrast change that keeps that order leaves the code unchanged. Histograms are
 * normalised per cell and square-rooted (Hellinger), then concatenated.
 *
 * Every eye region shares much the same overall texture statistics, so for each pattern the mean
 * over all cells is subtracted: what is left is how texture is laid out across the eye region,
 * which differs between people. Without this, other people's crops look ~70% similar and their
 * scans agree on many of the bits the fuzzy extractor relies on.
 */
export function lbpHistogram(image, width, height, { cellsX, cellsY }) {
    const histogram = new Float64Array(cellsX * cellsY * LBP_BINS);
    const counts = new Float64Array(cellsX * cellsY);

    for (let y = 1; y < height - 1; y++) {
        for (let x = 1; x < width - 1; x++) {
            const centre = image[y * width + x];
            let code = 0;

            for (let bit = 0; bit < 8; bit++) {
                const [dx, dy] = LBP_OFFSETS[bit];

                if (image[(y + dy) * width + x + dx] >= centre) {
                    code |= 1 << bit;
                }
            }

            const cell = Math.floor((y * cellsY) / height) * cellsX + Math.floor((x * cellsX) / width);
            histogram[cell * LBP_BINS + UNIFORM_BIN[code]]++;
            counts[cell]++;
        }
    }

    const cells = cellsX * cellsY;
    const hellinger = Float64Array.from(histogram, (v, i) => Math.sqrt(v / (counts[Math.floor(i / LBP_BINS)] || 1)));
    const binMeans = new Float64Array(LBP_BINS);

    for (let i = 0; i < hellinger.length; i++) {
        binMeans[i % LBP_BINS] += hellinger[i] / cells;
    }

    return Float32Array.from(hellinger, (v, i) => v - binMeans[i % LBP_BINS]);
}
