// Copies the browser runtimes the periocular authenticator needs into public/, so the site
// serves them itself instead of loading code from a third-party CDN, and tries to download
// MediaPipe's face landmark model. Runs after `npm install`; safe to run again.

import { copyFile, mkdir, readdir, stat, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const FACE_MODEL_URL =
    'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task';

async function copyMatching(fromDir, toDir, pattern) {
    await mkdir(toDir, { recursive: true });
    const files = (await readdir(fromDir)).filter((name) => pattern.test(name));

    for (const name of files) {
        await copyFile(join(fromDir, name), join(toDir, name));
    }

    console.log(`periocular: copied ${files.length} file(s) to ${toDir.replace(root, '.')}`);
}

async function exists(path) {
    return stat(path).then(() => true, () => false);
}

await copyMatching(
    join(root, 'node_modules/@mediapipe/tasks-vision/wasm'),
    join(root, 'public/vendor/mediapipe/wasm'),
    /\.(js|wasm)$/,
);
await copyMatching(
    join(root, 'node_modules/onnxruntime-web/dist'),
    join(root, 'public/vendor/onnxruntime'),
    /^ort-wasm.*\.(mjs|wasm)$/,
);

const modelPath = join(root, 'public/models/face_landmarker.task');

if (await exists(modelPath)) {
    console.log('periocular: face_landmarker.task already present');
} else {
    try {
        const response = await fetch(FACE_MODEL_URL);

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        await mkdir(dirname(modelPath), { recursive: true });
        await writeFile(modelPath, Buffer.from(await response.arrayBuffer()));
        console.log('periocular: downloaded face_landmarker.task');
    } catch (error) {
        console.warn(`periocular: could not download face_landmarker.task (${error.message}).`);
        console.warn('periocular: the browser will load it from Google\'s CDN instead. To self-host, download');
        console.warn(`periocular: ${FACE_MODEL_URL} into public/models/.`);
    }
}
