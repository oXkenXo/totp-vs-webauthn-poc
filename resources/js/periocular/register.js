// Registration page: camera -> blink challenge -> eye crops -> features -> fuzzy extractor ->
// key from secret + PIN -> sign server challenge -> send public key + helper data.

import { PERIOCULAR_CONFIG } from './config.js';
import { EyeCamera, PeriocularError, captureEyeCrops, countdown, playChime, runLivenessChallenge, waitForFace } from './camera.js';
import { forgetExpiredSecrets, rememberSecret } from './device-secret.js';
import { loadFeatureExtractor } from './features.js';
import { enroll } from './fuzzy-extractor.js';
import { buildMessage, deriveKeyPair, signMessage, wipe } from './keys.js';
import { postJson, reportFailure } from './api.js';

const root = document.getElementById('periocular-register');
const form = document.getElementById('periocular-form');
const statusEl = document.getElementById('periocular-status');
const button = document.getElementById('periocular-start');
const camera = new EyeCamera(document.getElementById('periocular-video'), document.getElementById('periocular-overlay'));
const STATUS_TONES = {
    info: 'border-gray-200 bg-gray-50 text-gray-800',
    active: 'border-blue-200 bg-blue-50 text-blue-900',
    ok: 'border-green-300 bg-green-50 text-green-800',
    error: 'border-red-300 bg-red-50 text-red-800',
};
const setStatus = (text, tone = 'active') => {
    statusEl.textContent = text;
    statusEl.className = `mb-3 rounded-lg border px-4 py-3 text-center text-base font-semibold transition-colors sm:text-lg ${STATUS_TONES[tone] ?? STATUS_TONES.info}`;
};

// Start the download while the user fills in the form; a failure is reported when it is needed.
loadFeatureExtractor().catch(() => {});
forgetExpiredSecrets().catch(() => {});

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const pin = form.pin.value;

    if (!/^\d{6,12}$/.test(pin)) {
        return setStatus('PIN harus 6–12 digit angka.');
    }

    if (pin !== form.pin_confirmation.value) {
        return setStatus('Konfirmasi PIN tidak sama.');
    }

    button.disabled = true;
    let secret = null;
    let keys = null;

    try {
        setStatus(form.glasses.checked ? 'Pakai kacamata kamu dulu. Menyalakan kamera...' : 'Menyalakan kamera dan memuat model...');
        const extractor = await loadFeatureExtractor();
        await camera.start();

        await waitForFace(camera, setStatus);
        await runLivenessChallenge(camera, setStatus);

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
                await waitForFace(camera, setStatus);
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

        const enrollment = enroll(enrollConditions);
        secret = enrollment.secret;
        keys = deriveKeyPair(secret, pin, enrollment.helper.salt);

        const { challenge } = await postJson(root.dataset.optionsUrl);
        const signature = signMessage(buildMessage('register', challenge), keys.privateKey);

        await postJson(root.dataset.storeUrl, {
            public_key: keys.publicKeyHex,
            signature,
            model_version: extractor.version,
            helper_data: enrollment.helper,
            trust_device: form.remember.checked,
        });

        // Optional, so a browser that cannot store it must not undo the enrollment.
        const remembered =
            form.remember.checked &&
            (await rememberSecret(enrollment.helper.salt, secret).then(
                () => true,
                (error) => {
                    console.warn('Periocular: could not keep the enrollment secret on this device.', error);

                    return false;
                },
            ));

        playChime('success');
        setStatus(
            remembered
                ? 'Berhasil terdaftar! Supaya login lebih stabil, tambah rekaman di hari atau cahaya lain dari perangkat ini.'
                : 'Berhasil! Biometrik periokular terdaftar; kunci privat sudah dihapus.',
            'ok',
        );
        form.pin.value = '';
        form.pin_confirmation.value = '';
        setTimeout(() => (window.location.href = root.dataset.doneUrl), remembered ? 3500 : 1500);
    } catch (error) {
        console.error(error);

        if (error instanceof PeriocularError) {
            reportFailure(root.dataset.failureUrl, error);
        }

        setStatus(error instanceof PeriocularError ? error.message : `Gagal: ${error.message}`, 'error');
        button.disabled = false;
    } finally {
        camera.stop();
        wipe(secret, keys?.privateKey);
    }
});
