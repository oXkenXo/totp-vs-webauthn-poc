// Liveness checks that need no trained model, kept free of browser APIs so they can be unit tested.
//
// 1. A random sequence of head movements: a video recorded beforehand cannot follow an order that
//    is only chosen when the login starts.
// 2. A flatness check: when a real head turns, the nose moves differently from the cheeks and the
//    face outline, so the landmarks no longer fit one perspective transform of the frontal view. A
//    photo (or a phone screen) that is tilted stays a flat plane and fits almost exactly.
//
// Neither stops a live, remotely controlled video or a real-time deepfake: RGB webcams cannot.

import { PERIOCULAR_CONFIG } from './config.js';

// MediaPipe face mesh indices: outer eye corners (subject's right and left eye) and nose tip.
const RIGHT_EYE_OUTER = 33;
const LEFT_EYE_OUTER = 263;
const NOSE_TIP = 1;

export const ACTIONS = {
    left: 'Toleh ke KIRI',
    right: 'Toleh ke KANAN',
    up: 'Lihat ke ATAS',
    down: 'Lihat ke BAWAH',
    blink: 'PEJAMKAN mata sampai ada bunyi (1 detik), lalu BUKA',
};

const TURNS = ['left', 'right'];

/**
 * Picks `steps` different actions in random order, always including one left/right turn (the
 * flatness check needs it).
 * @param {() => number} random returns [0, 1)
 * @returns {string[]}
 */
export function pickChallenge(steps, random = Math.random) {
    const pool = Object.keys(ACTIONS);

    for (let i = pool.length - 1; i > 0; i--) {
        const j = Math.floor(random() * (i + 1));
        [pool[i], pool[j]] = [pool[j], pool[i]];
    }

    const chosen = pool.slice(0, steps);

    if (!chosen.some((action) => TURNS.includes(action))) {
        chosen[Math.floor(random() * chosen.length)] = TURNS[Math.floor(random() * TURNS.length)];
    }

    return chosen;
}

/** Causes that a person trying to follow the instructions can run into. Not 'flat': that is a photo. */
const RETRYABLE = ['timeout', 'wrong_movement', 'not_centered'];

/**
 * Runs a movement challenge again, up to `attempts` times, when the user missed a movement. Every run
 * must pick a new random order, so a recording gains nothing over starting the whole scan again.
 * @template T
 * @param {(attempt: number) => Promise<T>} run
 * @param {number} attempts
 * @param {(error: Error, next: number) => (void|Promise<void>)} beforeRetry gets the number of the next attempt
 * @returns {Promise<{result: T, retries: string[]}>} retries: the cause of each run that failed
 */
export async function withRetries(run, attempts, beforeRetry) {
    const retries = [];

    for (;;) {
        try {
            return { result: await run(retries.length + 1), retries };
        } catch (error) {
            const cause = error.liveness?.cause;

            if (!RETRYABLE.includes(cause) || retries.length + 1 >= attempts) {
                throw error;
            }

            retries.push(cause);
            await beforeRetry(error, retries.length + 1);
        }
    }
}

/**
 * Where the nose tip sits relative to the middle of the eyes, in eye-corner spans, in the image
 * as the camera sees it (not mirrored). Turning to one's own left moves the nose to the camera's
 * right (dx > 0); looking up moves it towards the eyes (dy smaller).
 * @returns {{dx: number, dy: number}}
 */
export function noseOffset(landmarks, width, height) {
    const a = landmarks[RIGHT_EYE_OUTER];
    const b = landmarks[LEFT_EYE_OUTER];
    const nose = landmarks[NOSE_TIP];
    const span = Math.hypot((b.x - a.x) * width, (b.y - a.y) * height);

    return {
        dx: ((nose.x - (a.x + b.x) / 2) * width) / span,
        dy: ((nose.y - (a.y + b.y) / 2) * height) / span,
    };
}

/** Movement of the nose since the frontal baseline, positive in the direction of each action. */
export function movement(offset, baseline) {
    const dx = offset.dx - baseline.dx;
    const dy = offset.dy - baseline.dy;

    return { left: dx, right: -dx, up: -dy, down: dy };
}

const thresholdOf = (name) => {
    const { turnThreshold, pitchThreshold } = PERIOCULAR_CONFIG.liveness;

    return TURNS.includes(name) ? turnThreshold : pitchThreshold;
};

const OPPOSITE = { left: 'right', right: 'left', up: 'down', down: 'up' };

/** How far `other` may move while `action` is asked, before it counts as the wrong movement. */
const wrongLimit = (action, other) => {
    const { wrongMovementFactor, crossMovementFactor } = PERIOCULAR_CONFIG.liveness;

    return thresholdOf(other) * (other === OPPOSITE[action] ? wrongMovementFactor : crossMovementFactor);
};

/**
 * The movement other than the asked one that comes closest to its own limit, or passes it furthest.
 * @returns {{name: string, value: number}}
 */
export function strongestOther(action, moved) {
    const [name] = Object.keys(OPPOSITE)
        .filter((other) => other !== action)
        .sort((a, b) => moved[b] / wrongLimit(action, b) - moved[a] / wrongLimit(action, a));

    return { name, value: moved[name] };
}

/**
 * Eye-closure scores that count as closed and as open again, given the score with open eyes.
 * @param {number} openScore
 * @returns {{closed: number, open: number}}
 */
export function blinkThresholds(openScore) {
    const { closedRise, minClosed, openRise, minOpen } = PERIOCULAR_CONFIG.liveness.blink;

    return { closed: Math.max(minClosed, openScore + closedRise), open: Math.max(minOpen, openScore + openRise) };
}

/**
 * State of one movement step: 'done' when the asked movement is large enough, 'wrong' when a
 * different movement clearly happened first (a replayed video moving on its own). Movement along
 * the other axis needs to be larger to count as wrong, see crossMovementFactor.
 * @returns {'done'|'wrong'|'waiting'}
 */
export function judgeMovement(action, moved) {
    if (moved[action] >= thresholdOf(action)) {
        return 'done';
    }

    const other = strongestOther(action, moved);

    return other.value >= wrongLimit(action, other.name) ? 'wrong' : 'waiting';
}

/** Solves the square system m x = v (Gaussian elimination with partial pivoting). */
function solve(m, v) {
    const n = v.length;
    const a = m.map((row, i) => [...row, v[i]]);

    for (let col = 0; col < n; col++) {
        let pivot = col;

        for (let row = col + 1; row < n; row++) {
            if (Math.abs(a[row][col]) > Math.abs(a[pivot][col])) {
                pivot = row;
            }
        }

        [a[col], a[pivot]] = [a[pivot], a[col]];

        if (Math.abs(a[col][col]) < 1e-12) {
            return null;
        }

        for (let row = col + 1; row < n; row++) {
            const factor = a[row][col] / a[col][col];

            for (let k = col; k <= n; k++) {
                a[row][k] -= factor * a[col][k];
            }
        }
    }

    const x = new Array(n).fill(0);

    for (let row = n - 1; row >= 0; row--) {
        let sum = a[row][n];

        for (let k = row + 1; k < n; k++) {
            sum -= a[row][k] * x[k];
        }

        x[row] = sum / a[row][row];
    }

    return x;
}

/** Centres the points and scales them to an average distance of sqrt(2), for a stable fit. */
function normalize(points) {
    const cx = points.reduce((s, p) => s + p[0], 0) / points.length;
    const cy = points.reduce((s, p) => s + p[1], 0) / points.length;
    const spread = points.reduce((s, p) => s + Math.hypot(p[0] - cx, p[1] - cy), 0) / points.length || 1;
    const k = Math.SQRT2 / spread;

    return { points: points.map(([x, y]) => [(x - cx) * k, (y - cy) * k]), k };
}

/**
 * How far the face is from a flat surface: fits one homography (the transform any flat picture
 * undergoes when tilted or moved) from the frontal landmarks to the turned ones and returns the
 * RMS left-over error in eye-corner spans. A real head gives a clearly larger value than a photo.
 * @param {Array<[number, number]>} from points in pixels, frontal
 * @param {Array<[number, number]>} to the same points in pixels, turned
 * @param {number} span eye-corner distance in pixels in `to`
 */
export function flatnessResidual(from, to, span) {
    const a = normalize(from);
    const b = normalize(to);
    const ata = Array.from({ length: 8 }, () => new Array(8).fill(0));
    const atb = new Array(8).fill(0);

    const add = (row, value) => {
        for (let i = 0; i < 8; i++) {
            atb[i] += row[i] * value;

            for (let j = 0; j < 8; j++) {
                ata[i][j] += row[i] * row[j];
            }
        }
    };

    a.points.forEach(([x, y], i) => {
        const [u, v] = b.points[i];
        add([x, y, 1, 0, 0, 0, -x * u, -y * u], u);
        add([0, 0, 0, x, y, 1, -x * v, -y * v], v);
    });

    const h = solve(ata, atb);

    if (!h) {
        return 0;
    }

    let sumSquares = 0;

    a.points.forEach(([x, y], i) => {
        const w = h[6] * x + h[7] * y + 1;
        const u = (h[0] * x + h[1] * y + h[2]) / w;
        const v = (h[3] * x + h[4] * y + h[5]) / w;
        sumSquares += (u - b.points[i][0]) ** 2 + (v - b.points[i][1]) ** 2;
    });

    // Back from normalised units to pixels, then to eye-corner spans.
    return Math.sqrt(sumSquares / a.points.length) / b.k / span;
}

const average = (vectors) => vectors[0].map((_, i) => vectors.reduce((sum, v) => sum + v[i], 0) / vectors.length);

/** Cosine similarity of the averages of two sets of feature vectors: 1 is identical, about 0 is unrelated. */
export function similarity(first, second) {
    const a = average(first);
    const b = average(second);
    const dot = (x, y) => x.reduce((sum, v, i) => sum + v * y[i], 0);

    return dot(a, b) / Math.sqrt(dot(a, a) * dot(b, b) || 1);
}

/** Software cameras, which can show a video or a deepfake. Known by name only, so a renamed one gets through. */
export function isVirtualCamera(label) {
    return /virtual|\bobs\b|manycam|splitcam|xsplit|vcam|snap camera|deepface/i.test(label);
}

/** Landmarks as pixel points, for flatnessResidual(). */
export function toPixels(landmarks, width, height) {
    return landmarks.map((p) => [p.x * width, p.y * height]);
}

/** Eye-corner distance in pixels. */
export function eyeSpan(landmarks, width, height) {
    const a = landmarks[RIGHT_EYE_OUTER];
    const b = landmarks[LEFT_EYE_OUTER];

    return Math.hypot((b.x - a.x) * width, (b.y - a.y) * height);
}
