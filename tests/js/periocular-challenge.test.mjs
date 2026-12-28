// Runs the whole movement challenge with a simulated person, video or photo instead of a camera.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { PERIOCULAR_CONFIG } from '../../resources/js/periocular/config.js';
import { captureEyeCrops, ensureSameFace, runLivenessChallenge, waitForFace } from '../../resources/js/periocular/camera.js';

const { liveness, capture } = PERIOCULAR_CONFIG;
Object.assign(capture, { faceWaitMs: 900, enrollFaceWaitMs: 400, maxCaptureMs: 400, frameIntervalMs: 5 });
PERIOCULAR_CONFIG.warning.intervalMs = 10;
Object.assign(liveness, { stepTimeoutMs: 700, hintAfterMs: 500, centerTimeoutMs: 900, retryPauseMs: 10 });
Object.assign(liveness.hold, { minMs: 20, maxMs: 60 });

const WIDTH = 640;
const HEIGHT = 480;

/** Face mesh of a rough 3D head in eye-corner spans, with the points the code uses at their real index. */
function head() {
    const points = Array.from({ length: 478 }, (_, i) => {
        const theta = Math.sin(i * 12.9898) * 1.4;
        const phi = Math.sin(i * 78.233) * 1.2;

        return [0.85 * Math.sin(theta) * Math.cos(phi), 1.1 * Math.sin(phi), -0.7 * Math.cos(theta) * Math.cos(phi)];
    });
    points[33] = [-0.5, -0.2, -0.5];
    points[263] = [0.5, -0.2, -0.5];
    points[1] = [0, 0.3, -1.1];

    return points;
}

const HEAD = head();

/** Landmarks of the head turned by these angles, as fractions of the video size. */
function look(yawDeg, pitchDeg, flat = false) {
    const [yaw, pitch] = [yawDeg, pitchDeg].map((degrees) => (degrees * Math.PI) / 180);

    return HEAD.map(([x, y, z0]) => {
        const z = flat ? 0 : z0;
        const [x1, z1] = [x * Math.cos(yaw) + z * Math.sin(yaw), -x * Math.sin(yaw) + z * Math.cos(yaw)];
        const [y2, z2] = [y * Math.cos(pitch) - z1 * Math.sin(pitch), y * Math.sin(pitch) + z1 * Math.cos(pitch)];

        return { x: 0.5 + (900 * x1) / (6 + z2) / WIDTH, y: 0.5 + (900 * y2) / (6 + z2) / HEIGHT, z: z2 / 6 };
    });
}

const POSES = { KIRI: [-25, 0], KANAN: [25, 0], ATAS: [0, -20], BAWAH: [0, 20] };

/**
 * @param {(instruction: string, count: number) => ?object} behave called for every movement asked; returns
 *   what the camera sees: {pose} or {blink}, or null when nothing changes
 */
function simulate(behave, { flat = false, face = [1, 0], always = null } = {}) {
    let seen = {};
    let asked = 0;
    const camera = {
        video: { videoWidth: WIDTH, videoHeight: HEIGHT },
        showGuide() {},
        placement: () => ({ eyeSpan: 0.23, offsetX: 0, offsetY: 0 }),
        cropPeriocular: () => Float32Array.from(face),
        detect() {
            const { pose = [0, 0], blink = 0.05, faces = 1 } = always?.() ?? seen;

            return { faces, landmarks: faces === 1 ? look(...pose, flat) : null, blink };
        },
    };
    const onStatus = (text) => {
        // The hint repeats the instruction for someone who has not moved yet.
        if (/lebih (jauh|lama)\)$/.test(text)) {
            return;
        }

        const instruction = text.match(/^Gerakan \d dari \d: (?:Toleh ke |Lihat ke )?(KIRI|KANAN|ATAS|BAWAH|PEJAMKAN|sekarang BUKA)/)?.[1];
        seen = instruction && instruction !== 'sekarang BUKA' ? (behave(instruction, ++asked) ?? {}) : {};
    };

    return { run: () => runLivenessChallenge(camera, onStatus), asked: () => asked };
}

const obey = (instruction) => (instruction === 'PEJAMKAN' ? { blink: 0.8 } : { pose: POSES[instruction] });

test('someone who follows the instructions passes', async () => {
    const { retries, holds } = await simulate(obey).run();

    assert.deepEqual(retries, []);
    assert.equal(holds.length, liveness.steps + 1, 'the face is seen before, between and after the movements');
    assert.ok(holds.every((crops) => crops.length === liveness.hold.crops));
});

test('a missed movement is asked again, with more steps', async () => {
    const { retries, holds } = await simulate((instruction, count) => (count === 1 ? null : obey(instruction))).run();

    assert.deepEqual(retries, ['timeout']);
    assert.equal(holds.length, liveness.retrySteps + 1);
});

test('nobody passes by doing nothing, whatever is asked', async () => {
    const person = simulate(() => null);

    await assert.rejects(person.run(), (error) => error.liveness.cause === 'timeout');
    assert.equal(person.asked(), liveness.attempts);
});

test('a video that keeps moving never gets an instruction', async () => {
    let frame = 0;
    const poses = Object.values(POSES);
    const video = simulate(obey, { always: () => ({ pose: poses[Math.floor(frame++ / 3) % 4] }) });

    await assert.rejects(video.run(), (error) => error.liveness.cause === 'not_centered');
    assert.equal(video.asked(), 0);
});

test('a tilted photo is refused', async () => {
    const photo = simulate((instruction) => {
        // Turned further than a head, because a flat nose moves much less.
        const [yaw, pitch] = POSES[instruction] ?? [0, 0];

        return instruction === 'PEJAMKAN' ? { blink: 0.8 } : { pose: [-1.6 * yaw, -1.6 * pitch] };
    }, { flat: true });

    await assert.rejects(photo.run(), (error) => ['flat', 'timeout', 'wrong_movement'].includes(error.liveness.cause));
});

test('a second face in view stops the scan', async () => {
    await assert.rejects(simulate(() => ({ faces: 2 })).run(), (error) => error.reason === 'no_face');
});

test('doing the movements and then showing a photo of the owner is refused', async () => {
    const extractor = { extract: async (crop) => crop };
    const owner = Array.from({ length: 15 }, () => Float32Array.of(0.05, 1));
    const { holds } = await simulate(obey).run();

    await assert.rejects(ensureSameFace(extractor, holds, owner), (error) => error.liveness.cause === 'face_changed');
    await ensureSameFace(extractor, holds, [Float32Array.of(1, 0.3)]);

    // One moment with another face is enough, also when the photo was shown first.
    const swapped = [[Float32Array.of(0, 1)], ...holds.slice(1)];
    await assert.rejects(ensureSameFace(extractor, swapped, owner), (error) => error.liveness.cause === 'face_changed');
    await assert.rejects(ensureSameFace(extractor, [[Float32Array.of(0, 0)]], owner), 'nothing to compare is not a match');
});

/** A face that sits still in the oval, in light that is wrong for the first `darkFrames` frames. */
function sitting(darkFrames) {
    let frames = 0;

    return {
        video: { videoWidth: WIDTH, videoHeight: HEIGHT },
        showGuide() {},
        placement: () => ({ eyeSpan: 0.23, offsetX: 0, offsetY: 0, eyeCenterX: 320, eyeCenterY: 200 }),
        cropPeriocular: () => new Float32Array(96 * 48).fill(0.5),
        get lightProblem() {
            return frames <= darkFrames ? 'Cahaya kurang.' : null;
        },
        detect: () => ({ faces: 1, landmarks: look(0, 0), blink: 0.05, pose: { yaw: 0, pitch: 0 }, frame: ++frames }),
        seen: () => frames,
    };
}

test('enrolling waits for good light, logging in only gets a warning', async () => {
    const enrolling = sitting(10);
    const messages = [];
    await waitForFace(enrolling, (text) => messages.push(text), { wellLit: true });
    assert.ok(enrolling.seen() > 10);
    assert.equal(messages[0], 'Cahaya kurang.');

    const loggingIn = sitting(Infinity);
    await waitForFace(loggingIn, () => {});
    assert.equal(loggingIn.seen(), 3);

    await assert.rejects(waitForFace(sitting(Infinity), () => {}, { wellLit: true }), (error) => error.reason === 'poor_capture' && /Cahaya kurang/.test(error.message));
});

test('no eyes are recorded for enrolling while the light is bad', async () => {
    const enrolling = sitting(10);
    assert.equal((await captureEyeCrops(enrolling, 4, () => {}, () => {}, { wellLit: true })).length, 4);
    assert.ok(enrolling.seen() > 10);

    await assert.rejects(captureEyeCrops(sitting(Infinity), 4, () => {}, () => {}, { wellLit: true }), (error) => error.reason === 'poor_capture');
    assert.equal((await captureEyeCrops(sitting(Infinity), 4, () => {})).length, 4);
});
