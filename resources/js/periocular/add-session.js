// "Tambah rekaman" page, for a user who is already logged in: records the eyes once more, in other
// light or on another day, as an extra template that locks the same secret. The secret only ever comes
// from the eyes, so they must still match the account.

import { PERIOCULAR_CONFIG } from './config.js';
import { EyeCamera, PeriocularError, captureEyeCrops, countdown, ensureSameFace, playChime, runLivenessChallenge, waitForFace } from './camera.js';
import { loadFeatureExtractor } from './features.js';
import { reproduce } from './fuzzy-extractor.js';
import { deriveKeyPair, wipe } from './keys.js';
import { postJson } from './api.js';
import { saveTemplate } from './save-template.js';

const root = document.getElementById('periocular-session');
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

function unlockSecret(features, helper) {
    const { secret } = reproduce(features, helper);

    if (secret) {
        return secret;
    }

    throw new PeriocularError(
        'not_recognized',
        'Mata belum cocok dengan rekaman lama. Coba di tempat yang mirip saat mendaftar, atau daftar ulang.',
    );
}

loadFeatureExtractor().catch(() => {});

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const pin = form.pin.value;

    if (!/^\d{6,12}$/.test(pin)) {
        return setStatus('Isi PIN yang kamu pakai saat mendaftar (6–12 digit).');
    }

    button.disabled = true;
    // On a phone the button is below the camera, out of sight of the instructions.
    statusEl.scrollIntoView({ block: 'start' });
    let secret = null;
    let keys = null;

    try {
        setStatus('Menyalakan kamera dan memuat model...');
        const extractor = await loadFeatureExtractor();
        const enrolled = await postJson(root.dataset.optionsUrl);

        if (extractor.version !== enrolled.model_version) {
            throw new Error('Metode pengenalan mata sudah diperbarui sejak kamu mendaftar. Daftarkan ulang biometrik periokular.');
        }

        await camera.start();
        await waitForFace(camera, setStatus, { wellLit: true });
        const { holds } = await runLivenessChallenge(camera, setStatus, { wellLit: true });

        const { enrollStages, enrollFrames, stagePauseMs } = PERIOCULAR_CONFIG.capture;
        const crops = [];

        for (let stage = 1; stage <= enrollStages; stage++) {
            const prefix = `Tahap ${stage}/${enrollStages}`;

            if (stage > 1) {
                await countdown(`${prefix}: geser posisi duduk atau kepala sedikit, tetap di dalam oval`, stagePauseMs, setStatus);
            }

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

        camera.stop();
        setStatus('Memproses fitur mata di perangkat ini...');
        const features = [];

        for (const crop of crops) {
            features.push(await extractor.extract(crop));
        }

        await ensureSameFace(extractor, holds, features);
        const helper = enrolled.helper_data;
        secret = unlockSecret(features, helper);
        keys = deriveKeyPair(secret, pin, helper.salt);

        // A fresh challenge: the first one may have expired while the camera was recording.
        const { challenge } = await postJson(root.dataset.optionsUrl);
        const saved = await saveTemplate({
            kind: 'session',
            challenge,
            storeUrl: root.dataset.storeUrl,
            secret,
            privateKey: keys.privateKey,
            features,
        });

        playChime('success');
        setStatus(
            saved.remaining > 0
                ? `Rekaman tersimpan. Masih bisa menambah ${saved.remaining} lagi di hari atau cahaya lain.`
                : 'Rekaman tersimpan. Semua rekaman sudah lengkap.',
            'ok',
        );
        form.pin.value = '';
        setTimeout(() => (window.location.href = root.dataset.doneUrl), 2500);
    } catch (error) {
        console.error(error);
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
