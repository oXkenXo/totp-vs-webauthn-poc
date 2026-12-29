// Webcam + MediaPipe Face Landmarker: finds the eyes, crops the periocular region and runs a
// random movement challenge. Video frames never leave the browser.

import { FaceLandmarker, FilesetResolver } from '@mediapipe/tasks-vision';
import { PERIOCULAR_CONFIG } from './config.js';
import {
    ACTIONS, blinkThresholds, eyeSpan, flatnessResidual, isVirtualCamera, judgeMovement, movement, noseOffset, pickChallenge,
    similarity, strongestOther, toPixels, withRetries,
} from './liveness.js';
import { captureWarning, keepSharpest, lightImbalance, lightProblem, meanBrightness, placementProblem, sharpness, steady } from './quality.js';

// MediaPipe face mesh indices: outer eye corners (subject's right and left eye), forehead, chin, nose tip.
const RIGHT_EYE_OUTER = 33;
const LEFT_EYE_OUTER = 263;
const FOREHEAD = 10;
const CHIN = 152;
const NOSE_TIP = 1;

// What positions and movements are measured with; shown to the user, see drawFace().
const MEASURED_POINTS = [RIGHT_EYE_OUTER, LEFT_EYE_OUTER, FOREHEAD, CHIN, NOSE_TIP];
const DOT_COLORS = { eyes: '#4ade80', movement: '#60a5fa' };

const GUIDE_COLORS = { idle: 'rgba(255, 255, 255, 0.7)', ok: '#22c55e', bad: '#ef4444' };

// Closer than this (eye-corner distance in pixels) is required for a usable crop.
// Lowered to 44px so 480p/720p laptop webcams work at a comfortable sitting distance.
const MIN_EYE_DISTANCE_PX = 44;

let audioCtx = null;

const CHIMES = { step: [1046.5], closed: [1568], success: [880, 1318.5] };

/** Plays a lightweight Face ID–style chime using Web Audio API (no external audio files). */
export function playChime(type = 'step') {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        audioCtx ??= new AudioCtx();
        if (audioCtx.state === 'suspended') {
            audioCtx.resume().catch(() => {});
        }

        const now = audioCtx.currentTime;

        CHIMES[type].forEach((freq, i) => {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(freq, now + i * 0.09);
            gain.gain.setValueAtTime(0.0001, now + i * 0.09);
            gain.gain.exponentialRampToValueAtTime(0.12, now + i * 0.09 + 0.015);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + i * 0.09 + 0.16);
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start(now + i * 0.09);
            osc.stop(now + i * 0.09 + 0.17);
        });
    } catch {
        // Ignore audio failures (e.g. autoplay policy or unsupported environment).
    }
}

const degrees = (radians) => (radians * 180) / Math.PI;

/**
 * Head pose from landmark depth. MediaPipe's z uses roughly the same scale as x (normalised by
 * image width), so y is converted to that scale first. Looking straight at the camera gives about
 * 0 for both; only the magnitude is used. Must match head_pose() in research/periocular_crop.py.
 * @returns {{yaw: number, pitch: number}} degrees
 */
export function headPose(landmarks, width, height) {
    const right = landmarks[RIGHT_EYE_OUTER];
    const left = landmarks[LEFT_EYE_OUTER];
    const top = landmarks[FOREHEAD];
    const chin = landmarks[CHIN];

    return {
        yaw: degrees(Math.atan2(left.z - right.z, left.x - right.x)),
        pitch: degrees(Math.atan2(chin.z - top.z, ((chin.y - top.y) * height) / width)),
    };
}

const median = (values) => {
    if (values.length === 0) {
        return null;
    }

    const sorted = [...values].sort((a, b) => a - b);

    return sorted[Math.floor(sorted.length / 2)];
};

/** @returns {Float32Array} width*height luminance values in [0, 1] */
function grayscale(context, width, height) {
    const rgba = context.getImageData(0, 0, width, height).data;
    const gray = new Float32Array(width * height);

    for (let i = 0; i < gray.length; i++) {
        gray[i] = (0.299 * rgba[i * 4] + 0.587 * rgba[i * 4 + 1] + 0.114 * rgba[i * 4 + 2]) / 255;
    }

    return gray;
}

export class PeriocularError extends Error {
    /**
     * @param {string} reason One of the server's PeriocularFailure::REASONS:
     *   no_face, liveness_failed, not_recognized, camera_error, virtual_camera, poor_capture.
     * @param {?{cause: string, asked?: string, seen?: string, value: number}} liveness Why a
     *   'liveness_failed' happened, logged so the thresholds in config.js can be tuned from real
     *   attempts: cause is one of PeriocularFailure::CAUSES, value the measurement that failed.
     */
    constructor(reason, message, liveness = null) {
        super(message);
        this.reason = reason;
        this.liveness = liveness;
    }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function createLandmarker() {
    const { cdnWasmBase, cdnModelUrl, wasmBase, modelUrl } = PERIOCULAR_CONFIG.mediapipe;
    const create = async (wasm, modelAssetPath) =>
        FaceLandmarker.createFromOptions(await FilesetResolver.forVisionTasks(wasm), {
            baseOptions: { modelAssetPath, delegate: 'GPU' },
            runningMode: 'VIDEO',
            numFaces: 2, // two so we can refuse frames with more than one face
            outputFaceBlendshapes: true,
        });

    try {
        return await create(cdnWasmBase, cdnModelUrl);
    } catch (cdnError) {
        console.warn('MediaPipe CDN not reachable, using the copies on this server.', cdnError);
        return create(wasmBase, modelUrl);
    }
}

export class EyeCamera {
    /**
     * @param {HTMLVideoElement} video
     * @param {HTMLCanvasElement} overlay Drawn on top of the video to show the crop box.
     * @param {HTMLElement} warningBox Shows what to improve during the scan, such as too little light.
     */
    constructor(video, overlay, warningBox) {
        this.video = video;
        this.overlay = overlay;
        this.warningBox = warningBox;
        this.warning = null;
        this.lightProblem = null;
        this.stream = null;
        this.landmarker = null;
        this.lastTimestamp = 0;
        this.guideState = 'idle';
        this.face = null; // landmarks of the last frame, drawn over the video
        this.interrupted = false;
        // Closing, leaving or hiding the page must switch the camera off at once, without relying on
        // the browser to do it. The running scan then fails in ensureActive().
        this.onLeave = (event) => {
            if (event.type === 'pagehide' || document.hidden) {
                this.interrupted = true;
                this.stop();
            }
        };

        const { width, height } = PERIOCULAR_CONFIG.crop;
        this.cropCanvas = document.createElement('canvas');
        this.cropCanvas.width = width;
        this.cropCanvas.height = height;
        this.cropContext = this.cropCanvas.getContext('2d', { willReadFrequently: true });
        // The whole frame, only for its brightness.
        this.frameCanvas = document.createElement('canvas');
        this.frameCanvas.width = 32;
        this.frameCanvas.height = 24;
        this.frameContext = this.frameCanvas.getContext('2d', { willReadFrequently: true });
    }

    async start() {
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new PeriocularError('camera_error', 'Browser ini tidak mendukung akses kamera (butuh HTTPS).');
        }

        this.interrupted = false;
        this.warning = null;
        this.lightProblem = null;
        this.nextCheckAt = 0;
        this.steadyWarning = steady(PERIOCULAR_CONFIG.warning.checks);
        this.steadyLight = steady(PERIOCULAR_CONFIG.warning.checks);
        window.addEventListener('pagehide', this.onLeave);
        document.addEventListener('visibilitychange', this.onLeave);

        try {
            this.stream = await navigator.mediaDevices.getUserMedia({
                video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' },
                audio: false,
            });
        } catch (error) {
            throw new PeriocularError('camera_error', 'Izin kamera ditolak atau kamera tidak tersedia.');
        }

        if (this.stream.getVideoTracks().some((track) => isVirtualCamera(track.label))) {
            this.stop();
            throw new PeriocularError('virtual_camera', 'Kamera virtual tidak diizinkan. Pilih kamera asli perangkat ini di pengaturan browser.');
        }

        // The page may have been left while the permission prompt was open.
        if (this.interrupted || document.hidden) {
            this.interrupted = true;
            this.stop();
        }

        this.ensureActive();
        this.video.srcObject = this.stream;

        try {
            await this.video.play();
        } catch (error) {
            this.ensureActive();
            throw error;
        }

        this.overlay.width = this.video.videoWidth;
        this.overlay.height = this.video.videoHeight;
        this.showGuide('idle');
        this.landmarker ??= await createLandmarker();
        await sleep(PERIOCULAR_CONFIG.capture.settleMs);
        this.ensureActive();
    }

    /** Throws when the camera was switched off because the user left the page during a scan. */
    ensureActive() {
        if (this.interrupted) {
            throw new PeriocularError('camera_error', 'Kamera dimatikan karena halaman ini ditinggalkan. Tetap di halaman ini, lalu coba lagi.');
        }
    }

    stop() {
        window.removeEventListener('pagehide', this.onLeave);
        document.removeEventListener('visibilitychange', this.onLeave);
        this.stream?.getTracks().forEach((track) => track.stop());
        this.stream = null;
        this.face = null;
        this.video.srcObject = null;
        this.overlay.getContext('2d').clearRect(0, 0, this.overlay.width, this.overlay.height);
        this.warningBox.hidden = true;
    }

    /** Checks light and distance now and then, and shows what to improve. Works in every phase of the scan. */
    updateWarning(faces, landmarks, pose) {
        const { intervalMs } = PERIOCULAR_CONFIG.warning;
        const { maxYawDeg, maxPitchDeg } = PERIOCULAR_CONFIG.quality;

        // A turned head looks smaller and catches the light on one side, which is what the movements ask for.
        if (performance.now() < this.nextCheckAt || (pose && (Math.abs(pose.yaw) > maxYawDeg || Math.abs(pose.pitch) > maxPitchDeg))) {
            return;
        }

        this.nextCheckAt = performance.now() + intervalMs;
        const { width, height } = this.frameCanvas;
        this.frameContext.drawImage(this.video, 0, 0, width, height);
        const geometry = landmarks ? this.geometry(landmarks) : null;
        const crop = geometry ? this.readCrop(geometry) : null;

        const seen = {
            faces,
            frame: meanBrightness(grayscale(this.frameContext, width, height)),
            eyes: crop ? meanBrightness(crop) : null,
            imbalance: crop ? lightImbalance(crop, this.cropCanvas.width, this.cropCanvas.height) : null,
            eyeSpan: landmarks ? this.placement(landmarks).eyeSpan : 0,
        };
        this.warning = this.steadyWarning(captureWarning(seen, PERIOCULAR_CONFIG.warning));
        this.lightProblem = this.steadyLight(lightProblem(seen, PERIOCULAR_CONFIG.warning));

        // Only on a change, because screen readers announce it.
        if (this.warningBox.textContent !== (this.warning ?? '')) {
            this.warningBox.textContent = this.warning ?? '';
        }

        this.warningBox.hidden = this.warning === null;
    }

    /** The message of a failed scan, plus what was wrong with the light or distance when it ended. */
    explain(error) {
        const mayBeTheCause = ['not_recognized', 'liveness_failed'].includes(error.reason);

        return mayBeTheCause && this.warning ? `${error.message} ${this.warning}` : error.message;
    }

    /**
     * Runs the landmarker on the current frame.
     * @returns {{faces: number, landmarks: ?Array, blink: number}}
     */
    detect() {
        this.ensureActive();
        const timestamp = Math.max(performance.now(), this.lastTimestamp + 1);
        this.lastTimestamp = timestamp;
        const result = this.landmarker.detectForVideo(this.video, timestamp);
        const faces = result.faceLandmarks.length;

        if (faces !== 1) {
            this.updateWarning(faces, null, null);
            this.face = null;
            this.draw();

            return { faces, landmarks: null, blink: 0, pose: null };
        }

        const scores = Object.fromEntries(
            (result.faceBlendshapes[0]?.categories ?? []).map((c) => [c.categoryName, c.score]),
        );
        const blink = Math.max(scores.eyeBlinkLeft ?? 0, scores.eyeBlinkRight ?? 0);
        const landmarks = result.faceLandmarks[0];

        const pose = headPose(landmarks, this.video.videoWidth, this.video.videoHeight);
        this.updateWarning(faces, landmarks, pose);
        this.face = landmarks;
        this.draw();

        return { faces, landmarks, blink, pose };
    }

    /**
     * Where the face sits relative to the oval guide.
     * @returns {{eyeSpan: number, offsetX: number, offsetY: number, eyeCenterX: number, eyeCenterY: number}}
     *   eyeSpan and offsets as fractions of the video width/height; eye centre in pixels.
     */
    placement(landmarks) {
        const w = this.video.videoWidth;
        const h = this.video.videoHeight;
        const a = landmarks[RIGHT_EYE_OUTER];
        const b = landmarks[LEFT_EYE_OUTER];
        const nose = landmarks[NOSE_TIP];
        const { centerX, centerY } = PERIOCULAR_CONFIG.quality.guide;

        return {
            eyeSpan: Math.hypot((b.x - a.x) * w, (b.y - a.y) * h) / w,
            offsetX: nose.x - centerX,
            offsetY: nose.y - centerY,
            eyeCenterX: ((a.x + b.x) / 2) * w,
            eyeCenterY: ((a.y + b.y) / 2) * h,
        };
    }

    /** Recolours the oval guide ('idle', 'ok' or 'bad') and redraws the overlay. */
    showGuide(state) {
        this.guideState = state;
        this.draw();
    }

    /** Eye-corner geometry in video pixels, or null when the face is too far away. */
    geometry(landmarks) {
        const w = this.video.videoWidth;
        const h = this.video.videoHeight;
        const a = landmarks[RIGHT_EYE_OUTER];
        const b = landmarks[LEFT_EYE_OUTER];
        const ax = a.x * w;
        const ay = a.y * h;
        const bx = b.x * w;
        const by = b.y * h;
        const distance = Math.hypot(bx - ax, by - ay);

        if (distance < MIN_EYE_DISTANCE_PX) {
            return null;
        }

        const angle = Math.atan2(by - ay, bx - ax);
        const { upwardShift } = PERIOCULAR_CONFIG.crop;
        // "Up" in the face's own frame, so the shift follows a tilted head.
        const cx = (ax + bx) / 2 + Math.sin(angle) * upwardShift * distance;
        const cy = (ay + by) / 2 - Math.cos(angle) * upwardShift * distance;

        return { cx, cy, angle, distance };
    }

    /**
     * Crops, rotates and scales the eye region to a fixed-size grayscale image.
     * @returns {?Float32Array} width*height luminance values in [0, 1], or null if unusable.
     */
    cropPeriocular(landmarks) {
        const geometry = this.geometry(landmarks);

        return geometry ? this.readCrop(geometry) : null;
    }

    /** @returns {Float32Array} */
    readCrop(geometry) {
        const { width, height, spanFactor } = PERIOCULAR_CONFIG.crop;
        const scale = width / (spanFactor * geometry.distance);
        const ctx = this.cropContext;

        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.translate(width / 2, height / 2);
        ctx.scale(scale, scale);
        ctx.rotate(-geometry.angle);
        ctx.translate(-geometry.cx, -geometry.cy);
        ctx.drawImage(this.video, 0, 0, this.video.videoWidth, this.video.videoHeight);

        return grayscale(ctx, width, height);
    }

    draw() {
        const ctx = this.overlay.getContext('2d');
        ctx.clearRect(0, 0, this.overlay.width, this.overlay.height);
        this.drawGuide(ctx);

        if (this.face) {
            this.drawFace(ctx, this.face);
        }
    }

    /**
     * Shows the user which data is taken: a box around the eye region with a dot on every cell whose texture
     * becomes numbers (features.texture), and dots on the points used to measure position and movement.
     */
    drawFace(ctx, landmarks) {
        const { width: w, height: h } = this.overlay;
        const geometry = this.geometry(landmarks);

        const dot = (x, y, color, radius) => {
            ctx.beginPath();
            ctx.arc(x, y, radius, 0, 2 * Math.PI);
            ctx.fillStyle = color;
            ctx.fill();
            // Visible on every skin tone and in bright light.
            ctx.strokeStyle = 'rgba(0, 0, 0, 0.55)';
            ctx.lineWidth = radius / 3;
            ctx.stroke();
        };

        if (geometry) {
            const { width, height, spanFactor } = PERIOCULAR_CONFIG.crop;
            const { cellsX, cellsY } = PERIOCULAR_CONFIG.features.texture;
            const boxW = spanFactor * geometry.distance;
            const boxH = (boxW * height) / width;
            const cell = boxW / cellsX;

            ctx.save();
            ctx.translate(geometry.cx, geometry.cy);
            ctx.rotate(geometry.angle);
            ctx.strokeStyle = DOT_COLORS.eyes;
            ctx.lineWidth = 3;
            ctx.strokeRect(-boxW / 2, -boxH / 2, boxW, boxH);

            for (let row = 0; row < cellsY; row++) {
                for (let column = 0; column < cellsX; column++) {
                    dot(((column + 0.5) / cellsX - 0.5) * boxW, ((row + 0.5) / cellsY - 0.5) * boxH, DOT_COLORS.eyes, cell * 0.14);
                }
            }

            ctx.restore();
        }

        const radius = Math.max(4, Math.min(w, h) * 0.009);

        for (const index of MEASURED_POINTS) {
            dot(landmarks[index].x * w, landmarks[index].y * h, DOT_COLORS.movement, radius);
        }
    }

    /** Face-shaped oval sized for the middle of the allowed eye-span range. */
    drawGuide(ctx) {
        const w = this.overlay.width;
        const h = this.overlay.height;

        if (!w || !h) {
            return;
        }

        const { centerX, centerY, minEyeSpan, maxEyeSpan } = PERIOCULAR_CONFIG.quality.guide;
        // A face is roughly 2.2 outer-eye-corner spans wide and 1.32 times as tall as it is wide.
        const radiusX = Math.min((((minEyeSpan + maxEyeSpan) / 2) * w * 2.1) / 2, w * 0.4);
        const radiusY = Math.min(radiusX * 1.32, h * 0.44);

        ctx.save();
        ctx.strokeStyle = GUIDE_COLORS[this.guideState];
        ctx.lineWidth = 5;
        ctx.setLineDash(this.guideState === 'idle' ? [14, 10] : []);
        ctx.beginPath();
        ctx.ellipse(centerX * w, centerY * h, radiusX, radiusY, 0, 0, 2 * Math.PI);
        ctx.stroke();
        ctx.restore();
    }
}

/**
 * Waits until the face sits in the oval guide for a moment, so the blink challenge does not fail
 * while the user is still getting into position after pressing the button.
 * @param {{wellLit?: boolean}} options wellLit: also wait for good light, for recordings that every later login
 *   and the comparison with other accounts depend on
 */
export async function waitForFace(camera, onStatus, { wellLit = false } = {}) {
    const { faceWaitMs, enrollFaceWaitMs, frameIntervalMs } = PERIOCULAR_CONFIG.capture;
    const { intervalMs, checks } = PERIOCULAR_CONFIG.warning;
    const deadline = performance.now() + (wellLit ? enrollFaceWaitMs : faceWaitMs);
    // Long enough for the light to have been judged since the face came into view.
    const steadyFramesNeeded = wellLit ? Math.ceil(((checks + 1) * intervalMs) / frameIntervalMs) : 3;
    let steadyFrames = 0;
    let lastMessage = null;

    const say = (message) => {
        if (message !== lastMessage) {
            lastMessage = message;
            onStatus(message);
        }
    };

    while (performance.now() < deadline) {
        const { faces, landmarks } = camera.detect();
        const problem = faces === 1
            ? placementProblem(camera.placement(landmarks), PERIOCULAR_CONFIG.quality.guide) ?? (wellLit ? camera.lightProblem : null)
            : faces > 1
              ? 'Pastikan hanya ada satu wajah di depan kamera.'
              : 'Masukkan wajah ke dalam oval.';

        if (problem) {
            steadyFrames = 0;
            camera.showGuide('bad');
            say(problem);
        } else {
            camera.showGuide('ok');
            say('Posisi pas, tahan sebentar...');

            if (++steadyFrames >= steadyFramesNeeded) {
                return;
            }
        }

        await sleep(frameIntervalMs);
    }

    camera.showGuide('idle');
    throw new PeriocularError(wellLit && camera.lightProblem ? 'poor_capture' : 'no_face', `${lastMessage ?? 'Wajah tidak terdeteksi.'} Lalu coba lagi.`);
}

/**
 * Random movement challenge (see liveness.js): a few movements in an order chosen now, each within
 * a time limit, facing the camera again in between. Turns are also checked for flatness, so a
 * tilted photo or phone screen fails. A recorded video cannot follow an order it did not know;
 * a live, remotely controlled video or a real-time deepfake still can. A missed movement gives a new
 * challenge instead of ending the scan.
 * @returns {Promise<{retries: string[], holds: Float32Array[][]}>} retries: why each earlier challenge was missed, for
 *   the log; holds: for ensureSameFace()
 */
export async function runLivenessChallenge(camera, onStatus, options = {}) {
    const { attempts, retryPauseMs, steps, retrySteps } = PERIOCULAR_CONFIG.liveness;
    const run = (attempt) => runChallenge(camera, onStatus, attempt === 1 ? steps : retrySteps);
    const { retries, result: holds } = await withRetries(run, attempts, async (error, next) => {
        console.info(`Periocular liveness: attempt ${next - 1} missed`, error.liveness);
        camera.showGuide('bad');
        onStatus(`Gerakan belum terbaca. Hadap lurus ke kamera, gerakannya diganti (percobaan ${next} dari ${attempts}).`);
        await sleep(retryPauseMs);
        await waitForFace(camera, onStatus, options);
    });

    return { retries, holds };
}

/** @returns {Promise<Float32Array[][]>} eye crops from every moment the head had to be still */
async function runChallenge(camera, onStatus, steps) {
    const config = PERIOCULAR_CONFIG.liveness;
    const challenge = pickChallenge(steps);
    const w = () => camera.video.videoWidth;
    const h = () => camera.video.videoHeight;
    let wrongSince = null;

    /** One frame with exactly one face, or null; throws when that takes too long, as the face may be swapped. */
    const frame = () => {
        const result = camera.detect();

        if (result.faces === 1) {
            wrongSince = null;

            return result;
        }

        wrongSince ??= performance.now();

        if (performance.now() - wrongSince > (result.faces > 1 ? config.maxExtraFaceMs : config.maxMissingFaceMs)) {
            throw new PeriocularError('no_face', result.faces > 1 ? 'Terdeteksi lebih dari satu wajah.' : 'Wajah hilang dari kamera.');
        }

        return null;
    };

    onStatus('Tatap kamera dan tahan sebentar...');
    const center = await holdStill(camera, frame, null);
    const blinkLimits = blinkThresholds(center.blink);
    const holds = [center.crops];
    let still = center;
    let flattest = Infinity;

    for (const [index, action] of challenge.entries()) {
        const step = `Gerakan ${index + 1} dari ${challenge.length}`;
        onStatus(`${step}: ${ACTIONS[action]}`);
        camera.showGuide('idle');

        const deadline = performance.now() + config.stepTimeoutMs;
        const hintAt = performance.now() + config.hintAfterMs;
        let hinted = false;
        let eyesClosed = false;
        let done = false;
        let furthest = 0; // how close the asked movement came, logged when time runs out

        while (!done && performance.now() < deadline) {
            const result = frame();

            if (!hinted && !eyesClosed && performance.now() >= hintAt) {
                hinted = true;
                onStatus(`${step}: ${ACTIONS[action]} (${action === 'blink' ? 'tahan tertutup lebih lama' : 'gerakkan kepala lebih jauh'})`);
            }

            if (result) {
                // From where the head was just held, so standing a little off centre is not a movement.
                const moved = movement(noseOffset(result.landmarks, w(), h()), still.offset);
                furthest = Math.max(furthest, action === 'blink' ? result.blink : moved[action]);

                if (action === 'blink') {
                    if (!eyesClosed && result.blink > blinkLimits.closed) {
                        eyesClosed = true;
                        // Someone with closed eyes cannot read the screen; phones may be muted.
                        playChime('closed');
                        navigator.vibrate?.(80);
                        onStatus(`${step}: sekarang BUKA mata`);
                    } else if (eyesClosed && result.blink < blinkLimits.open) {
                        done = true;
                    }
                } else {
                    const verdict = judgeMovement(action, moved);

                    if (verdict === 'wrong') {
                        const { name, value } = strongestOther(action, moved);

                        throw new PeriocularError('liveness_failed', 'Gerakan tidak sesuai perintah. Ikuti perintah di layar, lalu coba lagi.', {
                            cause: 'wrong_movement', asked: action, seen: name, value,
                        });
                    }

                    if (verdict === 'done') {
                        done = true;

                        if (action === 'left' || action === 'right') {
                            const residual = flatnessResidual(
                                toPixels(still.landmarks, w(), h()),
                                toPixels(result.landmarks, w(), h()),
                                eyeSpan(result.landmarks, w(), h()),
                            );
                            flattest = Math.min(flattest, residual);
                            console.info(`Periocular liveness: flatness residual ${residual.toFixed(4)} on ${action}`);
                        }
                    }
                }
            }

            await sleep(30);
        }

        if (!done) {
            throw new PeriocularError('liveness_failed', `Waktu habis untuk "${ACTIONS[action]}". Coba lagi dan ikuti perintahnya.`, {
                cause: 'timeout', asked: action, value: furthest,
            });
        }

        camera.showGuide('ok');
        playChime('step');
        onStatus('Bagus. Hadap kamera lagi dan tahan.');
        still = await holdStill(camera, frame, { offset: center.offset, eyesOpenBelow: blinkLimits.open, action });
        holds.push(still.crops);
    }

    if (flattest < config.minFlatnessResidual) {
        throw new PeriocularError('liveness_failed', 'Wajah terlihat datar seperti foto atau layar. Gunakan wajah asli di depan kamera.', {
            cause: 'flat', value: flattest,
        });
    }

    onStatus('Gerakan sudah sesuai. Tatap kamera sebentar...');
    playChime('step');

    return holds;
}

/**
 * Waits until the head is still for a random time, facing the camera as in `center` when given.
 * @param {?{offset: {dx: number, dy: number}, eyesOpenBelow: number, action: string}} center null for the first time
 * @returns {Promise<{offset: {dx: number, dy: number}, blink: number, landmarks: Array, crops: Float32Array[]}>}
 */
async function holdStill(camera, frame, center) {
    const { centerTimeoutMs, centerThreshold, hold } = PERIOCULAR_CONFIG.liveness;
    const deadline = performance.now() + centerTimeoutMs;
    const holdMs = hold.minMs + Math.random() * (hold.maxMs - hold.minMs);
    const distance = (a, b) => Math.max(Math.abs(a.dx - b.dx), Math.abs(a.dy - b.dy));
    let closest = Infinity;
    let since = 0;
    let frames = [];

    while (performance.now() < deadline) {
        const result = frame();
        const offset = result && noseOffset(result.landmarks, camera.video.videoWidth, camera.video.videoHeight);
        const offCenter = result && center ? distance(offset, center.offset) : 0;

        if (result && center) {
            closest = Math.min(closest, offCenter);
        }

        if (!result || (center && (offCenter >= centerThreshold || result.blink >= center.eyesOpenBelow))) {
            frames = [];
        } else {
            if (frames.length === 0 || distance(offset, frames[0].offset) > hold.maxShift) {
                frames = [];
                since = performance.now();
            }

            frames.push({ offset, blink: result.blink, landmarks: result.landmarks, crop: camera.cropPeriocular(result.landmarks) });
            const crops = frames.flatMap(({ crop }) => (crop ? [crop] : []));

            if (performance.now() - since >= holdMs && frames.length >= hold.minFrames && crops.length >= hold.crops) {
                return {
                    offset: { dx: median(frames.map((f) => f.offset.dx)), dy: median(frames.map((f) => f.offset.dy)) },
                    blink: median(frames.map((f) => f.blink)),
                    landmarks: result.landmarks,
                    crops: crops.slice(-hold.crops),
                };
            }
        }

        await sleep(30);
    }

    throw new PeriocularError('liveness_failed', 'Kepala belum diam menghadap kamera. Coba lagi.', {
        cause: 'not_centered', ...(center ? { asked: center.action } : {}), value: closest,
    });
}

/**
 * Makes sure the eyes that were recorded belong to the face that did the movements, so nobody can do
 * the movements and then hold up a photo of the account's owner.
 * @param {Float32Array[][]} holds from runLivenessChallenge()
 * @param {Float32Array[]} features of the recorded eyes
 */
export async function ensureSameFace(extractor, holds, features) {
    const values = [];

    for (const crops of holds) {
        const seen = [];

        for (const crop of crops) {
            seen.push(await extractor.extract(crop));
        }

        values.push(similarity(seen, features));
    }

    const lowest = Math.min(...values);
    console.info(`Periocular liveness: same face ${values.map((v) => v.toFixed(2)).join(', ')}`);

    // Written so that a value that could not be computed also fails.
    if (!(lowest >= PERIOCULAR_CONFIG.liveness.minSameFaceSimilarity)) {
        throw new PeriocularError('liveness_failed', 'Muka yang direkam berbeda dengan muka yang melakukan gerakan. Ulangi, dan tetap di depan kamera sampai selesai.', {
            cause: 'face_changed', value: Math.max(lowest, 0),
        });
    }
}

/**
 * Collects eye-region crops, only from frames where the face sits in the oval guide, the eyes are
 * open, the head faces the camera and holds still, and the light is usable. It gathers more good
 * frames than needed and keeps the sharpest. Rejected frames produce a hint so the user can adjust.
 * @param {(message: string) => void} onHint
 * @param {{wellLit?: boolean}} options see waitForFace()
 * @returns {Promise<Float32Array[]>}
 */
export async function captureEyeCrops(camera, count, onProgress, onHint = () => {}, { wellLit = false } = {}) {
    const { frameIntervalMs, maxCaptureMs, maxBlinkScore, oversample } = PERIOCULAR_CONFIG.capture;
    const quality = PERIOCULAR_CONFIG.quality;
    const { width: cropW, height: cropH } = PERIOCULAR_CONFIG.crop;
    const target = Math.ceil(count * oversample);
    const deadline = performance.now() + maxCaptureMs;
    const candidates = [];
    const stats = { yaw: [], pitch: [], brightness: [], eyeSpan: [], imbalance: [] };
    const rejected = { noFace: 0, placement: 0, eyesClosed: 0, pose: 0, moving: 0, tooFar: 0, light: 0 };
    let previousEye = null;
    let lastHint = null;

    const reject = (key, message) => {
        rejected[key]++;
        camera.showGuide('bad');

        if (message !== lastHint) {
            lastHint = message;
            onHint(message);
        }
    };

    while (candidates.length < target && performance.now() < deadline) {
        const { faces, landmarks, blink, pose } = camera.detect();
        const place = faces === 1 ? camera.placement(landmarks) : null;
        const placeProblem = place ? placementProblem(place, quality.guide) : null;
        const motion = place && previousEye
            ? Math.hypot(place.eyeCenterX - previousEye.x, place.eyeCenterY - previousEye.y) / (place.eyeSpan * camera.video.videoWidth)
            : 0;
        previousEye = place ? { x: place.eyeCenterX, y: place.eyeCenterY } : null;

        if (faces !== 1) {
            reject('noFace', faces > 1 ? 'Pastikan hanya ada satu wajah di depan kamera.' : 'Wajah tidak terlihat. Masukkan wajah ke dalam oval.');
        } else if (placeProblem) {
            reject('placement', placeProblem);
        } else if (wellLit && camera.lightProblem) {
            reject('light', camera.lightProblem);
        } else if (blink >= maxBlinkScore) {
            reject('eyesClosed', 'Buka mata dan tatap kamera.');
        } else if (Math.abs(pose.yaw) > quality.maxYawDeg) {
            reject('pose', 'Hadapkan wajah lurus ke kamera, jangan menoleh.');
        } else if (Math.abs(pose.pitch) > quality.maxPitchDeg) {
            reject('pose', 'Luruskan kepala, jangan menunduk atau mendongak.');
        } else if (motion > quality.maxMotion) {
            reject('moving', 'Tahan posisi sebentar, jangan bergerak.');
        } else {
            camera.showGuide('ok');
            const crop = camera.cropPeriocular(landmarks);
            const brightness = crop ? meanBrightness(crop) : null;
            const imbalance = crop ? lightImbalance(crop, cropW, cropH) : null;

            if (!crop) {
                reject('tooFar', 'Dekatkan wajah ke kamera.');
            } else if (brightness < quality.minBrightness) {
                reject('light', 'Terlalu gelap. Tambah cahaya dari depan wajah.');
            } else if (brightness > quality.maxBrightness) {
                reject('light', 'Terlalu silau. Kurangi cahaya yang langsung mengenai wajah.');
            } else if (imbalance > quality.maxLightImbalance) {
                reject('light', 'Cahaya hanya dari satu sisi. Hadapkan wajah ke sumber cahaya.');
            } else {
                candidates.push({ crop, sharpness: sharpness(crop, cropW, cropH) });
                stats.yaw.push(pose.yaw);
                stats.pitch.push(pose.pitch);
                stats.brightness.push(brightness);
                stats.eyeSpan.push(place.eyeSpan);
                stats.imbalance.push(imbalance);
                lastHint = null;
                onProgress(Math.min(candidates.length, target), target);
            }
        }

        await sleep(frameIntervalMs);
    }

    camera.showGuide('idle');
    const kept = keepSharpest(candidates, count);
    const fmt = (values, digits = 2) => median(values)?.toFixed(digits);

    // Logged for calibrating the quality limits against real captures.
    console.info(
        `Periocular capture: ${kept.length}/${count} kept of ${candidates.length} good frames; ` +
            `median yaw ${fmt(stats.yaw, 1)}, pitch ${fmt(stats.pitch, 1)}, brightness ${fmt(stats.brightness)}, ` +
            `eye span ${fmt(stats.eyeSpan, 3)}, light imbalance ${fmt(stats.imbalance)}, ` +
            `sharpness kept ${fmt(kept.map((c) => c.sharpness), 4)} / all ${fmt(candidates.map((c) => c.sharpness), 4)}; ` +
            `rejected ${JSON.stringify(rejected)}`,
    );

    if (kept.length < count) {
        const totalRejected = Object.values(rejected).reduce((a, b) => a + b, 0);
        const reason = rejected.noFace * 2 >= totalRejected ? 'no_face' : 'poor_capture';

        throw new PeriocularError(reason, `${lastHint ?? 'Tidak cukup frame mata yang jelas.'} Lalu coba lagi.`);
    }

    return kept.map((c) => c.crop);
}

/** Shows a countdown message, e.g. between registration stages. */
export async function countdown(message, ms, onStatus) {
    for (let left = Math.ceil(ms / 1000); left > 0; left--) {
        onStatus(`${message} (${left})`);
        await sleep(1000);
    }
}
