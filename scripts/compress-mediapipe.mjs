// Replaces MediaPipe's .wasm files with Brotli versions (14.7 MB becomes 2.8 MB) for the Docker image.
// Vercel refuses responses over 4.5 MB; everywhere else it only makes the first scan start sooner.
// docker-apache.conf serves them under the original names.

import { readdir, readFile, unlink, writeFile } from 'node:fs/promises';
import { promisify } from 'node:util';
import { brotliCompress, constants } from 'node:zlib';

const directory = new URL('../public/vendor/mediapipe/wasm/', import.meta.url);
const files = (await readdir(directory)).filter((name) => name.endsWith('.wasm'));

if (files.length === 0) {
    throw new Error('No MediaPipe .wasm files found: run copy-periocular-assets.mjs first.');
}

await Promise.all(files.map(async (name) => {
    const source = new URL(name, directory);
    const compressed = await promisify(brotliCompress)(await readFile(source), {
        params: { [constants.BROTLI_PARAM_QUALITY]: 11, [constants.BROTLI_PARAM_LGWIN]: 24 },
    });

    await writeFile(new URL(`${name}.br`, directory), compressed);
    await unlink(source);
    console.log(`periocular: ${name} compressed to ${(compressed.length / 1e6).toFixed(1)} MB`);
}));
