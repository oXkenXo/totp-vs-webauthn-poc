// The fitted part of the features: one matrix that shrinks the directions in which the SAME person
// varies between photos (light, pose, expression), so what is left differs mostly between people.
// Made by `research/website_transform.py --export` from public photos of other people; no neural
// network. On those photos it brought the bits of different people from ~28% to ~50% apart.

import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex } from '@noble/hashes/utils.js';
import { PERIOCULAR_CONFIG } from './config.js';

const MAGIC = 'PTF1';
const HEADER_BYTES = 12;

/** Reads the file written by pack() in research/website_transform.py. */
export function parseTransform(buffer) {
    const view = new DataView(buffer);
    const magic = String.fromCharCode(...new Uint8Array(buffer, 0, 4));
    const inputSize = view.getUint32(4, true);
    const outputSize = view.getUint32(8, true);

    if (magic !== MAGIC || buffer.byteLength !== HEADER_BYTES + 4 * (inputSize + outputSize) + (inputSize * outputSize) / 2) {
        throw new Error('Berkas transformasi periokular rusak.');
    }

    const mean = new Float32Array(buffer, HEADER_BYTES, inputSize);
    const scale = new Float32Array(buffer, HEADER_BYTES + 4 * inputSize, outputSize);
    const packed = new Uint8Array(buffer, HEADER_BYTES + 4 * (inputSize + outputSize));
    const matrix = new Int8Array(inputSize * outputSize);

    for (let i = 0; i < packed.length; i++) {
        matrix[2 * i] = (packed[i] & 15) - 8;
        matrix[2 * i + 1] = (packed[i] >> 4) - 8;
    }

    return { inputSize, outputSize, mean, scale, matrix };
}

/** (features - mean) x matrix, scaled to unit length. */
export function applyTransform({ inputSize, outputSize, mean, scale, matrix }, features) {
    if (features.length !== inputSize) {
        throw new Error(`Transform expects ${inputSize} features, got ${features.length}.`);
    }

    const out = new Float64Array(outputSize);

    for (let i = 0; i < inputSize; i++) {
        const value = features[i] - mean[i];
        const row = i * outputSize;

        for (let j = 0; j < outputSize; j++) {
            out[j] += value * matrix[row + j];
        }
    }

    let norm = 0;

    for (let j = 0; j < outputSize; j++) {
        out[j] *= scale[j];
        norm += out[j] * out[j];
    }

    norm = Math.sqrt(norm) || 1;

    return Float32Array.from(out, (v) => v / norm);
}

/** Downloads the transform and refuses any other content than the one this version was built for. */
export async function loadTransform() {
    const { url, sha256: expected } = PERIOCULAR_CONFIG.transform;
    // The hash in the address makes browsers fetch a new file after an update instead of a cached one.
    const response = await fetch(`${url}?v=${expected.slice(0, 16)}`);

    if (!response.ok) {
        throw new Error(`Gagal mengunduh data pengenalan mata (HTTP ${response.status}). Muat ulang halaman.`);
    }

    const buffer = await response.arrayBuffer();

    if (bytesToHex(sha256(new Uint8Array(buffer))) !== expected) {
        throw new Error('Data pengenalan mata tidak sesuai versi website. Muat ulang halaman.');
    }

    return parseTransform(buffer);
}
