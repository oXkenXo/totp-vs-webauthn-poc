// Classic illumination-robust image descriptors for eye-region crops. Pure functions, so they run in
// tests without a camera. Must stay identical to clahe() and lbp_histogram() in research/evaluate.py,
// and textureHistogram() and edgeHistogram() to the same functions in research/website_transform.py.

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

/** 3x3 Gaussian blur (weights 1-2-1 in both directions), mirroring the image at the border. */
export function gaussianBlur3(image, width, height) {
    const reflect = (i, size) => (i < 0 ? -i : i >= size ? 2 * size - 2 - i : i);
    const rows = new Float64Array(width * height);
    const out = new Float64Array(width * height);

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const row = y * width;
            rows[row + x] = (image[row + reflect(x - 1, width)] + 2 * image[row + x] + image[row + reflect(x + 1, width)]) / 4;
        }
    }

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            out[y * width + x] =
                (rows[reflect(y - 1, height) * width + x] + 2 * rows[y * width + x] + rows[reflect(y + 1, height) * width + x]) / 4;
        }
    }

    return out;
}

// Equal pixels count as "at least as bright" whatever the rounding, so Python and every browser agree.
const LBP_TIE_TOLERANCE = 1e-5;

/** Uniform LBP histograms per cell at several neighbour distances, square-rooted (Hellinger). */
export function textureHistogram(image, width, height, { cellsX, cellsY, radii }) {
    const blurred = gaussianBlur3(image, width, height);
    const perRadius = cellsX * cellsY * LBP_BINS;
    const histogram = new Float64Array(perRadius * radii.length);
    const cellPixels = (width / cellsX) * (height / cellsY);

    radii.forEach((radius, r) => {
        for (let y = 0; y < height; y++) {
            for (let x = 0; x < width; x++) {
                const threshold = blurred[y * width + x] - LBP_TIE_TOLERANCE;
                let code = 0;

                for (let bit = 0; bit < 8; bit++) {
                    // Neighbours outside the crop take the value of the nearest border pixel.
                    const nx = clamp(x + LBP_OFFSETS[bit][0] * radius, 0, width - 1);
                    const ny = clamp(y + LBP_OFFSETS[bit][1] * radius, 0, height - 1);

                    if (blurred[ny * width + nx] >= threshold) {
                        code |= 1 << bit;
                    }
                }

                const cell = Math.floor((y * cellsY) / height) * cellsX + Math.floor((x * cellsX) / width);
                histogram[r * perRadius + cell * LBP_BINS + UNIFORM_BIN[code]]++;
            }
        }
    });

    return histogram.map((count) => Math.sqrt(count / cellPixels));
}

/**
 * How much a pixel at (x, y) of a block counts for each of the block's 2x2 cells: a Gaussian around
 * the block centre times linear interpolation between the cell centres.
 */
function blockWeights(cell) {
    const size = 2 * cell;
    const sigma = cell / 2;
    const axis = (i, c) =>
        Math.exp(-((i - size / 2 + 0.5) ** 2) / (2 * sigma ** 2)) * clamp(1 - Math.abs((i + 0.5) / cell - 0.5 - c), 0, 1);

    return Float64Array.from({ length: size * size * 4 }, (_, i) => {
        const c = i & 3;
        const pixel = i >> 2;

        return axis(Math.floor(pixel / size), c >> 1) * axis(pixel % size, c & 1);
    });
}

/**
 * Histograms of edge directions (oriented gradients): shape of brows, lids and lashes. Blocks of 2x2
 * cells overlap by one cell; each is normalised, clipped and normalised again, then square-rooted.
 */
export function edgeHistogram(image, width, height, { cell, bins, clip }) {
    const reflect = (i, size) => (i < 0 ? -i : i >= size ? 2 * size - 2 - i : i);
    const root = Float64Array.from(image, (v) => Math.sqrt(Math.max(v, 0)));
    const lowBin = new Uint8Array(width * height);
    const lowVote = new Float64Array(width * height);
    const highVote = new Float64Array(width * height);

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const gx = root[y * width + reflect(x + 1, width)] - root[y * width + reflect(x - 1, width)];
            const gy = root[reflect(y + 1, height) * width + x] - root[reflect(y - 1, height) * width + x];
            const magnitude = Math.sqrt(gx * gx + gy * gy);
            const turn = Math.atan2(gy, gx) / Math.PI;
            const position = (turn - Math.floor(turn)) * bins - 0.5;
            const low = Math.floor(position);
            const i = y * width + x;
            lowBin[i] = (low + bins) % bins;
            highVote[i] = magnitude * (position - low);
            lowVote[i] = magnitude - highVote[i];
        }
    }

    const size = 2 * cell;
    const weights = blockWeights(cell);
    const out = [];

    for (let by = 0; by + size <= height; by += cell) {
        for (let bx = 0; bx + size <= width; bx += cell) {
            const block = new Float64Array(4 * bins);

            for (let y = 0; y < size; y++) {
                for (let x = 0; x < size; x++) {
                    const i = (by + y) * width + bx + x;

                    for (let c = 0; c < 4; c++) {
                        const weight = weights[(y * size + x) * 4 + c];
                        block[c * bins + lowBin[i]] += weight * lowVote[i];
                        block[c * bins + ((lowBin[i] + 1) % bins)] += weight * highVote[i];
                    }
                }
            }

            const norm = Math.hypot(...block) + 0.01;
            const clipped = block.map((v) => Math.min(v / norm, clip));
            const clippedNorm = Math.hypot(...clipped) + 1e-3;
            clipped.forEach((v) => out.push(Math.sqrt(v / clippedNorm)));
        }
    }

    return Float64Array.from(out);
}
