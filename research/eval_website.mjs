// Runs the website's own code (features, transform, fuzzy extractor) on the LFW photos and compares it
// with research/website_transform.py. One photo stands for one login; 5 photos for the enrollment.
//
//   research/.venv/Scripts/python -I research/website_transform.py --parity 0   (and 1)
//   node research/eval_website.mjs 0                                            (and 1)
//   node research/eval_website.mjs 0 4     4 sessions of one photo each, compared with eval_sessions.py

import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { PERIOCULAR_CONFIG } from '../resources/js/periocular/config.js';
import { createFeatureExtractor, describeCrop } from '../resources/js/periocular/features.js';
import { addTemplate, decodeSoftBits, gaussianStream, softBits } from '../resources/js/periocular/fuzzy-extractor.js';
import { parseTransform } from '../resources/js/periocular/transform.js';

const half = process.argv[2] ?? '0';
const sessions = Number(process.argv[3] ?? 0);
const folder = new URL('results/lfw/paritas/', import.meta.url);
const read = async (name) => {
    const file = await readFile(fileURLToPath(new URL(name, folder)));

    return file.buffer.slice(file.byteOffset, file.byteOffset + file.byteLength);
};
const protocol = JSON.parse(new TextDecoder().decode(await read(`protocol${half}.json`)));
const pixels = new Uint8Array(await read('crops.bin'));
const reference = new Float32Array(await read('features.bin'));
const extractor = createFeatureExtractor(parseTransform(await read(`transform${half}.bin`)));
const { projectionCount, projectionSeed } = PERIOCULAR_CONFIG.fuzzyExtractor;
const size = PERIOCULAR_CONFIG.crop.width * PERIOCULAR_CONFIG.crop.height;
const cropOf = (photo) => Float32Array.from(pixels.subarray(photo * size, (photo + 1) * size), (v) => v / 255);

let worst = 0;

for (let photo = 0; photo < reference.length / protocol.dimension; photo++) {
    describeCrop(cropOf(photo)).forEach((v, i) => (worst = Math.max(worst, Math.abs(v - reference[photo * protocol.dimension + i]))));
}

console.log(`descriptors: largest difference with Python ${worst.toExponential(1)}`);

const next = gaussianStream(projectionSeed);
const planes = Float32Array.from({ length: projectionCount * extractor.dimension }, next);
const project = (features) =>
    Float64Array.from({ length: projectionCount }, (_, p) => {
        const row = p * extractor.dimension;
        let sum = 0;

        for (let d = 0; d < features.length; d++) {
            sum += planes[row + d] * features[d];
        }

        return sum;
    });

const first = project(await extractor.extract(cropOf(0)));
const difference = Math.max(...protocol.projections.map((v, i) => Math.abs(v - first[i])));
console.log(`projections: largest difference with Python ${difference.toExponential(1)}`);

const probes = [];

for (const [owner, person] of protocol.people.entries()) {
    for (const photo of person.probes) {
        probes.push({ owner, projections: project(await extractor.extract(cropOf(photo))) });
    }
}

const count = { genuine: 0, genuineAccepted: 0, impostor: 0, impostorAccepted: 0 };
const acceptedErrors = [];
const secret = Uint8Array.from({ length: 16 }, (_, i) => (i * 73 + 29) % 256);

for (const [owner, person] of protocol.people.entries()) {
    const photos = await Promise.all(person.enroll.map((photo) => extractor.extract(cropOf(photo))));
    const templates = sessions
        ? photos.slice(0, sessions).map((features) => addTemplate(secret, 'session', [features]))
        : [addTemplate(secret, 'default', photos)];
    const opens = ({ secret: found }) => found !== null && found.every((byte, i) => byte === secret[i]);

    for (const probe of probes) {
        // Same order as reproduce(): every template on its own, then all of them added up.
        const soft = templates.map((template) => softBits(probe.projections, template));
        let result = soft.map(decodeSoftBits).find(opens);

        if (!result && soft.length > 1) {
            result = decodeSoftBits(soft[0].map((_, i) => soft.reduce((sum, bits) => sum + bits[i], 0)));
        }

        const opened = result !== undefined && opens(result);
        const kind = probe.owner === owner ? 'genuine' : 'impostor';
        count[kind]++;
        count[`${kind}Accepted`] += opened ? 1 : 0;

        if (opened && kind === 'genuine') {
            acceptedErrors.push(result.bitErrors / result.codeLength);
        }
    }
}

acceptedErrors.sort((a, b) => a - b);
const [pythonRejected, pythonAccepted] = sessions
    ? JSON.parse(await readFile(new URL(`results/lfw/sesi${half}.json`, import.meta.url), 'utf8')).count[`keduanya ${sessions}`]
    : [protocol.genuine - protocol.genuine_accepted, protocol.impostor_accepted];
console.log(`owners rejected: ${count.genuine - count.genuineAccepted}/${count.genuine} (Python ${pythonRejected})`);
console.log(`others accepted: ${count.impostorAccepted}/${count.impostor} (Python ${pythonAccepted})`);
console.log(`wrong bits of accepted owners: median ${acceptedErrors[acceptedErrors.length >> 1].toFixed(3)}, highest ${acceptedErrors.at(-1).toFixed(3)}`);
