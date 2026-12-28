// Registration page: camera -> blink challenge -> eye crops -> features -> fuzzy extractor ->
// key from secret + PIN -> sign server challenge -> send public key + helper data.

import { PERIOCULAR_CONFIG } from './config.js';
import { EyeCamera, PeriocularError, captureEyeCrops, countdown, ensureSameFace, playChime, runLivenessChallenge, waitForFace } from './camera.js';
import { loadFeatureExtractor } from './features.js';
import { enroll, packProjections } from './fuzzy-extractor.js';
import { buildMessage, deriveKeyPair, signMessage, wipe } from './keys.js';
import { postJson, reportFailure } from './api.js';
import { pinProblem } from './pin.js';

const root = document.getElementById('periocular-register');
const form = document.getElementById('periocular-form');
const statusEl = document.getElementById('periocular-status');
const button = document.getElementById('periocular-start');
const camera = new EyeCamera(
    document.getElementById('periocular-video'),
    document.getElementById('periocular-overlay'),
    document.getElementById('periocular-warning'),
);
const STATUS_TONES = {
    info: 'border-gray-200 bg-gray-50 text-gray-800',
    active: 'border-blue-200 bg-blue-50 text-blue-900',
    ok: 'border-green-300 bg-green-50 text-green-800',
    error: 'border-red-300 bg-red-50 text-red-800',
};
const setStatus = (text, tone = 'active') => {
    statusEl.textContent = text;
    statusEl.className = `mb-3 rounded-lg border px-4 py-3 text-center text-base font-semibold transition-colors sm:text-lg ${STATUS_TONES[tone] ?? STATUS_TONES.info}`;

    if (tone === 'error') {
        statusEl.scrollIntoView({ block: 'nearest' });
    }
};

// Start the download while the user fills in the form; a failure is reported when it is needed.
loadFeatureExtractor().catch(() => {});

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const pin = form.pin.value;

    const problem = pinProblem(pin);

    if (problem) {
        return setStatus(problem, 'error');
    }

    if (pin !== form.pin_confirmation.value) {
        return setStatus('Konfirmasi PIN tidak sama.');
    }

    button.disabled = true;
    // On a phone the button is below the camera, out of sight of the instructions.
    statusEl.scrollIntoView({ block: 'start' });
    let secret = null;
    let keys = null;

    try {
        setStatus(form.glasses.checked ? 'Pakai kacamata kamu dulu. Menyalakan kamera...' : 'Menyalakan kamera dan memuat model...');
        // Fails now, not after the whole scan, when the password has to be confirmed again.
        await postJson(root.dataset.optionsUrl);
        const extractor = await loadFeatureExtractor();
        await camera.start();

        await waitForFace(camera, setStatus, { wellLit: true });
        const { retries, holds } = await runLivenessChallenge(camera, setStatus, { wellLit: true });

        // Glasses change the eye region more than lighting does, so someone who sometimes wears them
        // gets a template for each condition; both lock the same key.
        const conditions = form.glasses.checked
            ? [
                  { label: 'glasses', name: 'Pakai kacamata' },
                  { label: 'no-glasses', name: 'Tanpa kacamata' },
              ]
            : [{ label: 'default', name: null }];
        const { enrollStages, enrollFrames, stagePauseMs, conditionPauseMs } = PERIOCULAR_CONFIG.capture;
        const recorded = [];

        for (const [c, condition] of conditions.entries()) {
            if (c > 0) {
                await countdown(`Sekarang ${condition.name.toLowerCase()}: lepas kacamata kamu`, conditionPauseMs, setStatus);
                await waitForFace(camera, setStatus, { wellLit: true });
            }

            // Several stages with a small change in position in between, so the template keeps only
            // the bits that stay stable across natural variation instead of one frozen pose.
            const crops = [];

            for (let stage = 1; stage <= enrollStages; stage++) {
                const prefix = `${condition.name ? `${condition.name}, ` : ''}tahap ${stage}/${enrollStages}`;

                if (stage > 1) {
                    await countdown(`${prefix}: geser posisi duduk atau kepala sedikit, tetap di dalam oval`, stagePauseMs, setStatus);
                }

                setStatus(`${prefix}: tatap kamera dengan mata terbuka...`);
                crops.push(
                    ...(await captureEyeCrops(
                        camera,
                        enrollFrames,
                        (n, total) => setStatus(`${prefix}: merekam area mata ${n}/${total}...`),
                        setStatus,
                        { wellLit: true },
                    )),
                );
            }

            recorded.push({ label: condition.label, crops });
        }

        camera.stop();

        setStatus('Memproses fitur mata di perangkat ini...');
        const enrollConditions = [];

        for (const { label, crops } of recorded) {
            const features = [];

            for (const crop of crops) {
                features.push(await extractor.extract(crop));
            }

            enrollConditions.push({ label, features });
        }

        // The server compares the second condition (without glasses) with the first.
        await ensureSameFace(extractor, holds, enrollConditions[0].features);
        const enrollment = enroll(enrollConditions);
        secret = enrollment.secret;
        keys = deriveKeyPair(secret, pin, enrollment.helper.salt);

        const { challenge } = await postJson(root.dataset.optionsUrl);
        const signature = signMessage(buildMessage('register', challenge), keys.privateKey);

        setStatus('Memeriksa apakah muka ini sudah terdaftar di akun lain...');
        const { active } = await postJson(root.dataset.storeUrl, {
            public_key: keys.publicKeyHex,
            signature,
            model_version: extractor.version,
            helper_data: enrollment.helper,
            projections: enrollConditions.map(({ features }) => packProjections(features)),
            trust_device: form.remember.checked,
            retries,
        });

        playChime('success');
        setStatus(active ? 'Mata terdaftar! Login mata sudah aktif.' : 'Mata terekam! Tunjukkan kode di halaman berikutnya ke admin.', 'ok');
        form.pin.value = '';
        form.pin_confirmation.value = '';
        setTimeout(() => (window.location.href = root.dataset.doneUrl), 1500);
    } catch (error) {
        console.error(error);

        if (error instanceof PeriocularError) {
            reportFailure(root.dataset.failureUrl, error);
        }

        setStatus(
            error instanceof PeriocularError ? camera.explain(error) : error.duplicateFace ? error.message : `Gagal: ${error.message}`,
            'error',
        );
        button.disabled = false;
    } finally {
        camera.stop();
        wipe(secret, keys?.privateKey);
    }
});
