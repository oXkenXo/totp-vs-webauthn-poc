// Shared settings for the periocular authenticator. Everything here runs in the user's browser.
//
// Values marked RESEARCH are the knobs the feasibility study is meant to tune. Changing any of
// them changes the bits a scan produces, so existing enrollments stop matching: bump the matching
// version string so the server can tell old and new enrollments apart.

export const PERIOCULAR_CONFIG = {
    mediapipe: {
        // Loaded from public CDNs first: the runtime and model are ~18 MB, too slow to serve from a
        // home server behind a tunnel. Only these files are downloaded; nothing is sent to the CDNs.
        // Keep the version equal to @mediapipe/tasks-vision in package.json.
        cdnWasmBase: 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.2.3/wasm',
        cdnModelUrl:
            'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task',
        // Local copies, used when a CDN is unreachable. Copied/downloaded by `npm run assets:periocular`
        // (runs automatically after npm install).
        wasmBase: '/vendor/mediapipe/wasm',
        modelUrl: '/models/face_landmarker.task',
    },

    // Geometry of the eye-region crop, relative to the distance between the two outer eye corners.
    // Must stay identical to CROP_* in research/periocular_crop.py so research data matches the web.
    crop: {
        width: 96, // output pixels
        height: 48,
        spanFactor: 1.6, // crop width = spanFactor x eye-corner distance
        upwardShift: 0.12, // move the crop centre up (towards the brows), as a fraction of that distance
    },

    capture: {
        enrollStages: 2, // RESEARCH: registration records this many stages, with a pause to shift position
        enrollFrames: 20, // RESEARCH: frames kept per registration stage
        loginFrames: 15, // RESEARCH: frames averaged at login
        oversample: 1.5, // collect this many times more good frames, then keep only the sharpest
        stagePauseMs: 3000,
        conditionPauseMs: 8000, // time to take glasses off between the two enrollment conditions
        settleMs: 600, // after the camera starts, so its auto exposure can settle
        faceWaitMs: 20000, // how long to wait for the face to sit in the oval before the blink challenge
        enrollFaceWaitMs: 60000, // the same when the light must be good first: time to switch on a lamp or move
        frameIntervalMs: 70,
        maxCaptureMs: 20000, // per stage
        maxBlinkScore: 0.3, // frames are only kept while the eyeBlink score is below this (eyes open)
    },

    // Frames outside these limits are skipped (with a hint to the user), so enrollment and login
    // average comparable views. Must stay identical to QUALITY_* in research/periocular_crop.py.
    quality: {
        maxYawDeg: 20, // RESEARCH: head turned left/right
        maxPitchDeg: 20, // RESEARCH: head tilted up/down
        minBrightness: 0.07, // mean crop luminance in [0, 1]; relaxed for dim rooms and low-res laptop cams
        maxBrightness: 0.94, // brighter crops are washed out
        maxLightImbalance: 0.5, // |left - right| / (left + right) of the crop; above this one side is in shadow
        maxMotion: 0.05, // eye-centre movement between frames, as a fraction of the eye-corner span
        // Oval guide on the video, as fractions of the video size. The nose tip must sit near its
        // centre and the eye-corner span must be within range, so every crop has a similar scale.
        guide: { centerX: 0.5, centerY: 0.5, maxOffset: 0.16, minEyeSpan: 0.08, maxEyeSpan: 0.38 },
    },

    // Shown on top of the camera during the whole scan, before the limits above refuse anything. Enrolling and
    // adding a recording wait until the light is within these limits. In LFW photos
    // 99% of the crops are brighter than 0.28 and have an imbalance below 0.30.
    warning: {
        minBrightness: 0.18,
        maxBrightness: 0.82,
        maxLightImbalance: 0.32,
        backlight: 0.25, // the whole frame is this much brighter than the eyes
        minEyeSpan: 0.1,
        maxEyeSpan: 0.35,
        intervalMs: 250, // between two checks
        checks: 2, // this many checks in a row must agree before the warning changes, so it does not flicker
    },

    // Random movement challenge + flatness check (see liveness.js). Movements are measured as how far
    // the nose tip moves from its frontal position, in eye-corner spans.
    liveness: {
        steps: 2, // RESEARCH: 1 left/right turn (for 3D flatness check) + 1 random action for faster UX
        retrySteps: 3, // after a miss: 54 possible orders instead of 14, so trying again helps a video less
        attempts: 3, // scans rarely fail on the eyes but often on a movement, so ask new ones before giving up
        retryPauseMs: 1800, // time to read why and face the camera again
        stepTimeoutMs: 8000, // each movement must happen within this time after it is asked for
        hintAfterMs: 3500, // then tell the user how to make the movement easier to see
        centerTimeoutMs: 8000, // time to face the camera again between movements
        // Before every instruction the head must be still for a random time, so a video that just keeps moving
        // fails. The eyes seen in those moments must also be the ones recorded afterwards.
        hold: { minMs: 400, maxMs: 1000, minFrames: 5, crops: 3, maxShift: 0.05 },
        // RESEARCH: cosine similarity of the features. Between single LFW photos of different people it is above
        // this for 0.1% (99.9th percentile 0.20-0.21); within one scan the same eyes should be far higher.
        minSameFaceSimilarity: 0.2,
        maxMissingFaceMs: 1000, // a face that is gone longer may have been swapped
        maxExtraFaceMs: 300,
        turnThreshold: 0.12, // RESEARCH: nose shift counted as a left/right turn (~12 degrees)
        pitchThreshold: 0.085, // RESEARCH: nose shift counted as looking up/down
        centerThreshold: 0.1, // back within this of the frontal position counts as facing the camera
        wrongMovementFactor: 1.8, // the opposite movement this much past its threshold fails the step
        // RESEARCH: same for a movement along the other axis. Higher, because a phone held below the face
        // sees a turn partly as looking down: 2.3 and 3.1 times the threshold in the first phone logins.
        crossMovementFactor: 4,
        // RESEARCH: below this flatness residual (eye-corner spans) the "head" moved like a flat
        // picture. Synthetic test: flat picture ~0.005, real head turned 15 degrees ~0.07.
        minFlatnessResidual: 0.012,
        // RESEARCH: MediaPipe eyeBlink scores, relative to the user's own score with open eyes: looking
        // down at a phone already raises it. Closed must be at least `minClosed`.
        blink: { closedRise: 0.25, minClosed: 0.3, openRise: 0.1, minOpen: 0.2 },
    },

    // Descriptors of the eye region (see features.js). The first four must stay identical to GRID_*,
    // LCN_*, CLAHE_*, LBP_* and FUSION_WEIGHTS in research/evaluate.py; texture and edges to
    // LBP_RADII, LBP_CELLS and HOG_* in research/eval_features.py and website_transform.py.
    features: {
        grid: { width: 48, height: 24 }, // low-resolution grid of the LCN and CLAHE parts
        lcn: { radius: 3, epsilon: 0.05, clip: 3 }, // RESEARCH: window = (2 x radius + 1) grid cells
        clahe: { tilesX: 4, tilesY: 2, clipLimit: 2 }, // RESEARCH: tiles of 24x24 crop pixels
        lbp: { cellsX: 8, cellsY: 4 }, // RESEARCH: cells of 12x12 crop pixels
        // RESEARCH: weights of the three parts (sum to 1). LBP gets a 3x3 blur first: on its own it
        // fails in a dark, noisy room, and unblurred it drags the fusion down.
        fusion: { lcn: 0.5, clahe: 0.2, lbp: 0.3 },
        texture: { cellsX: 8, cellsY: 4, radii: [1, 2, 3] }, // LBP again, at three scales
        edges: { cell: 8, bins: 9, clip: 0.2 },
    },

    // Fitted matrix applied to the descriptors (see transform.js). `research/website_transform.py
    // --export` writes the file and prints its hash. Enrollments made with another file stop matching.
    transform: {
        url: '/models/periocular_transform.bin',
        sha256: '13664dd7b296b2fff9e4935c49a9e96c0953353cd46b36cf90eb220cb5bc251e',
    },

    fuzzyExtractor: {
        scheme: 'simhash-hadamard-rs-v3', // the code itself is fixed in error-correction.js
        // Random hyperplanes; each account keeps the 4096 its own eyes are most stable on.
        projectionCount: 8192,
        projectionSeed: 20261119,
        // RESEARCH: a successful login with at least this share of bit errors came from a condition
        // the templates do not cover well (another room, light from another side), so it is learned
        // as an extra template. The code gives up at 35-40%; not yet measured with a camera.
        adaptMinBitErrorRate: 0.2,
    },
};
