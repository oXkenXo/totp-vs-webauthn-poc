// Checks the liveness helpers: the random movement challenge, movement judging, and the flatness
// check that tells a turning head from a tilted photo or phone screen.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    ACTIONS, blinkThresholds, flatnessResidual, isVirtualCamera, judgeMovement, movement, noseOffset, pickChallenge, similarity,
    strongestOther, withRetries,
} from '../../resources/js/periocular/liveness.js';
import { PERIOCULAR_CONFIG } from '../../resources/js/periocular/config.js';

let seed = 11;
const rand = () => ((seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648);
const noise = (amount) => (rand() - 0.5) * 2 * amount;

/**
 * A rough 3D head: points on the front half of an ellipsoid (forehead, cheeks, chin) plus a nose
 * ridge sticking out, in eye-corner spans (outer eye corners at x = +-0.5).
 */
function head() {
    const points = [];

    for (let i = 0; i < 400; i++) {
        const theta = (rand() - 0.5) * Math.PI * 0.9; // left-right around the head
        const phi = (rand() - 0.5) * Math.PI * 0.8; // up-down
        points.push([0.85 * Math.sin(theta) * Math.cos(phi), 1.1 * Math.sin(phi), -0.7 * Math.cos(theta) * Math.cos(phi)]);
    }

    for (let i = 0; i < 40; i++) {
        const t = i / 39; // bridge to tip
        points.push([noise(0.03), 0.05 + 0.55 * t, -0.7 - 0.45 * t]);
    }

    return points;
}

/** Rotates around the vertical axis (yaw) and projects with a webcam-like pinhole camera. */
function view(points, yawDeg, { flat = false, distance = 6, jitter = 0.004 } = {}) {
    const yaw = (yawDeg * Math.PI) / 180;
    const focal = 600;

    return points.map(([x, y, z]) => {
        const depth = flat ? 0 : z;
        const rx = x * Math.cos(yaw) + depth * Math.sin(yaw);
        const rz = -x * Math.sin(yaw) + depth * Math.cos(yaw);

        return [focal * (rx / (distance + rz)) + noise(jitter * 100), focal * (y / (distance + rz)) + noise(jitter * 100)];
    });
}

test('a challenge has distinct actions and always a left or right turn', () => {
    for (let i = 0; i < 200; i++) {
        const challenge = pickChallenge(3, rand);
        assert.equal(new Set(challenge).size, 3);
        assert.ok(challenge.every((action) => action in ACTIONS));
        assert.ok(challenge.includes('left') || challenge.includes('right'));
    }
});

test('challenges vary, so a recording of one order rarely fits the next', () => {
    const orders = new Set(Array.from({ length: 500 }, () => pickChallenge(3, rand).join(',')));
    assert.ok(orders.size > 30, `${orders.size} different orders`);
});

test('turning to the left moves the nose to the camera right and counts as left', () => {
    const frontal = [];
    frontal[33] = { x: 0.4, y: 0.5 };
    frontal[263] = { x: 0.6, y: 0.5 };
    frontal[1] = { x: 0.5, y: 0.58 };
    const turned = structuredClone(frontal);
    turned[1] = { x: 0.535, y: 0.58 };

    const moved = movement(noseOffset(turned, 640, 480), noseOffset(frontal, 640, 480));
    assert.equal(judgeMovement('left', moved), 'done');
    assert.equal(judgeMovement('right', moved), 'waiting', 'a small turn the other way is not yet an error');

    turned[1] = { x: 0.55, y: 0.58 };
    const far = movement(noseOffset(turned, 640, 480), noseOffset(frontal, 640, 480));
    assert.equal(judgeMovement('right', far), 'wrong', 'a clear turn the other way fails the step');
    assert.equal(strongestOther('right', far).name, 'left', 'the log names the movement that was seen instead');
    assert.equal(judgeMovement('up', { left: 0.02, right: -0.02, up: 0.03, down: -0.03 }), 'waiting');
});

test('a turn seen from a phone below the face is not mistaken for looking down', () => {
    // Values logged as wrong_movement by the first phone testers.
    for (const down of [0.196, 0.259]) {
        assert.equal(judgeMovement('left', { left: 0.05, right: -0.05, up: -down, down }), 'waiting');
        assert.equal(judgeMovement('left', { left: 0.13, right: -0.13, up: -down, down }), 'done');
    }

    assert.equal(judgeMovement('left', { left: 0.05, right: -0.05, up: -0.4, down: 0.4 }), 'wrong', 'a large other movement still fails');
    assert.equal(judgeMovement('up', { left: 0, right: 0, up: -0.16, down: 0.16 }), 'wrong', 'so does the opposite one');
});

test('a missed movement gives a new challenge, a photo does not', async () => {
    const missed = (cause) => Object.assign(new Error(cause), { liveness: { cause } });
    /** Runs with the given outcomes: a cause fails, null succeeds. */
    const scan = async (outcomes, runs = []) => {
        const run = async () => {
            runs.push(outcomes[runs.length]);

            if (runs.at(-1)) {
                throw missed(runs.at(-1));
            }
        };

        return { ...(await withRetries(run, 3, () => {}).catch((error) => ({ failed: error.message }))), runs: runs.length };
    };

    assert.deepEqual((await scan(['timeout', 'wrong_movement', null])).retries, ['timeout', 'wrong_movement']);
    assert.deepEqual((await scan([null])).retries, []);
    assert.deepEqual(await scan(['timeout', 'timeout', 'not_centered', null]), { failed: 'not_centered', runs: 3 });
    assert.deepEqual(await scan(['flat', null]), { failed: 'flat', runs: 1 });
    await assert.rejects(withRetries(async () => { throw new Error('camera'); }, 3, () => {}), /camera/);
});

test('the recorded eyes are compared with the face that moved', () => {
    const { minSameFaceSimilarity: limit } = PERIOCULAR_CONFIG.liveness;
    const person = () => Array.from({ length: 512 }, () => noise(1));
    const scans = (base, count, amount) => Array.from({ length: count }, () => base.map((v) => v + noise(amount)));

    for (let i = 0; i < 20; i++) {
        const owner = person();
        assert.ok(similarity(scans(owner, 3, 1.5), scans(owner, 15, 1.5)) > 2 * limit, 'the same eyes a moment later');
        assert.ok(similarity(scans(person(), 3, 1.5), scans(owner, 15, 1.5)) < limit, 'a photo of someone else');
    }
});

test('software cameras are recognised by name, ordinary ones are not', () => {
    for (const label of ['OBS Virtual Camera', 'ManyCam Virtual Webcam', 'XSplit VCam', 'Snap Camera', 'OBS-Camera']) {
        assert.ok(isVirtualCamera(label), label);
    }

    for (const label of ['', 'Integrated Webcam (0bda:5539)', 'HD User Facing', 'camera2 1, facing front', 'Kamera Depan', 'FaceTime HD Camera', 'Logitech BRIO', 'Hobsons Webcam']) {
        assert.ok(!isVirtualCamera(label), label);
    }
});

test('blink limits follow the score of the open eyes', () => {
    assert.ok(0.348 > blinkThresholds(0.05).closed, 'a blink that was logged as missed now counts');

    for (const open of [0, 0.05, 0.2, 0.35]) {
        const limits = blinkThresholds(open);
        assert.ok(open < limits.open && limits.open < limits.closed, `open eyes at ${open} never count as closed`);
    }
});

test('a real head turning gives a clearly larger flatness residual than a tilted photo', () => {
    const face = head();
    const real = [];
    const photo = [];

    for (const yaw of [15, -15, 25]) {
        const front = view(face, 0);
        const turned = view(face, yaw);
        real.push(flatnessResidual(front, turned, eyeSpanOf(turned)));

        const photoFront = view(face, 0, { flat: true });
        const photoTurned = view(face, yaw, { flat: true });
        photo.push(flatnessResidual(photoFront, photoTurned, eyeSpanOf(photoTurned)));
    }

    console.info('flatness real head', real.map((r) => r.toFixed(4)), 'photo', photo.map((r) => r.toFixed(4)));
    assert.ok(Math.min(...real) > 0.025, `real head ${real}`);
    assert.ok(Math.max(...photo) < 0.008, `photo ${photo}`);
});

/** Eye-corner span of a projected synthetic head: points 0..399 are the ellipsoid; use its width / 1.7. */
function eyeSpanOf(projected) {
    const xs = projected.slice(0, 400).map((p) => p[0]);

    return (Math.max(...xs) - Math.min(...xs)) / 1.7;
}
