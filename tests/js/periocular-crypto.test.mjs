// Checks the browser-side fuzzy extractor + key derivation with synthetic feature vectors:
// the same person recovers the same key, another person and a wrong PIN do not, and a person
// enrolled with and without glasses unlocks the same key in either condition.
// Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { p256 } from '@noble/curves/nist.js';
import { hexToBytes, utf8ToBytes } from '@noble/hashes/utils.js';

globalThis.window = { location: { origin: 'https://example.test' } };
const { COMBINED, addTemplate, enroll, reproduce, templateDigest } = await import('../../resources/js/periocular/fuzzy-extractor.js');
const { deriveKeyPair, signMessage, buildMessage } = await import('../../resources/js/periocular/keys.js');

let seed = 7;
const rand = () => ((seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648);
const gauss = () => Math.sqrt(-2 * Math.log(rand() || 1e-9)) * Math.cos(2 * Math.PI * rand());
const person = () => Array.from({ length: 1152 }, gauss);
const scan = (base, noise) => {
    const v = base.map((x) => x + noise * gauss());
    const n = Math.hypot(...v);
    return Float32Array.from(v, (x) => x / n);
};
const scans = (base, count) => Array.from({ length: count }, () => scan(base, 0.5));

/**
 * The same person with glasses on: a large, consistent change to most of the eye region (frame
 * over the brows, lens magnification), strong enough that one template no longer matches. The
 * Hadamard code forgives smaller changes on its own.
 */
const withGlasses = (base) => base.map((x, i) => (i % 6 !== 5 ? gauss() * 1.2 : x));

const alice = person();
const bob = person();
const { secret, helper } = enroll([{ label: 'default', features: scans(alice, 20) }]);
const enrolled = deriveKeyPair(secret, '123456', helper.salt);

test('the same eyes recover the same secret and key', () => {
    const result = reproduce(scans(alice, 8), helper);
    assert.ok(result.secret);
    assert.equal(result.template, 'default');
    assert.equal(deriveKeyPair(result.secret, '123456', helper.salt).publicKeyHex, enrolled.publicKeyHex);
});

test('different eyes do not recover the secret', () => {
    const result = reproduce(scans(bob, 8), helper);
    assert.equal(result.secret, null);
    assert.equal(result.attempts.length, 1);
});

test('a wrong PIN gives a different key', () => {
    assert.notEqual(deriveKeyPair(secret, '654321', helper.salt).publicKeyHex, enrolled.publicKeyHex);
});

test('signatures verify against the enrolled public key', () => {
    const message = buildMessage('login', 'challenge');
    const signature = signMessage(message, enrolled.privateKey);
    assert.ok(p256.verify(hexToBytes(signature), utf8ToBytes(message), hexToBytes(enrolled.publicKeyHex)));
});

test('one template does not cover glasses; a template per condition unlocks the same key in both', () => {
    const carol = person();
    const carolGlasses = withGlasses(carol);

    const single = enroll([{ label: 'glasses', features: scans(carolGlasses, 20) }]);
    assert.ok(reproduce(scans(carolGlasses, 8), single.helper).secret, 'with glasses, as enrolled');
    assert.equal(reproduce(scans(carol, 8), single.helper).secret, null, 'without glasses, never enrolled');

    const both = enroll([
        { label: 'glasses', features: scans(carolGlasses, 20) },
        { label: 'no-glasses', features: scans(carol, 20) },
    ]);
    const key = deriveKeyPair(both.secret, '123456', both.helper.salt).publicKeyHex;
    const withThem = reproduce(scans(carolGlasses, 8), both.helper);
    const without = reproduce(scans(carol, 8), both.helper);

    assert.equal(withThem.template, 'glasses');
    assert.equal(without.template, 'no-glasses');
    assert.equal(deriveKeyPair(withThem.secret, '123456', both.helper.salt).publicKeyHex, key);
    assert.equal(deriveKeyPair(without.secret, '123456', both.helper.salt).publicKeyHex, key);
    assert.equal(reproduce(scans(bob, 8), both.helper).secret, null, 'someone else still fails both');
});

test('a login in a new place can be learned, making the next login there much closer', () => {
    const dave = person();
    // Another room: light from another direction shifts every feature a little.
    const shift = Array.from({ length: 1152 }, gauss);
    const otherRoom = dave.map((x, i) => x + 0.8 * shift[i]);
    const { helper } = enroll([{ label: 'default', features: scans(dave, 20) }]);

    const first = reproduce(scans(otherRoom, 15), helper);
    const firstErrors = first.attempts[0].bitErrors;
    assert.ok(first.secret, `the first login in the new room still succeeds (${firstErrors} bit errors)`);

    const learned = addTemplate(first.secret, 'adapt-1', scans(otherRoom, 15));
    const next = reproduce(scans(otherRoom, 15), { ...helper, templates: [learned] });
    const nextErrors = next.attempts[0].bitErrors;

    assert.ok(next.secret, 'the learned template alone unlocks the same secret');
    assert.deepEqual(next.secret, first.secret);
    assert.ok(nextErrors < firstErrors / 2, `bit errors ${firstErrors} -> ${nextErrors}`);

    helper.templates.push(learned);
    assert.equal(reproduce(scans(bob, 15), helper).secret, null, 'someone else still fails every template');
});

test('sessions that each differ too much on their own open together, but not for someone else', () => {
    const erin = person();
    // Every day has its own light: a large shift that differs from the other days.
    const day = () => {
        const shift = Array.from({ length: 1152 }, gauss);

        return erin.map((x, i) => x + 2.1 * shift[i]);
    };
    const { secret, helper } = enroll([{ label: 'default', features: scans(day(), 5) }]);
    helper.templates.push(...[1, 2, 3].map((n) => addTemplate(secret, `session-${n}`, scans(day(), 5))));

    const result = reproduce(scans(day(), 5), helper);
    assert.equal(result.template, COMBINED);
    assert.deepEqual(result.secret, secret);
    assert.equal(result.attempts.length, 5);
    assert.equal(reproduce(scans(bob, 15), helper).secret, null);
});

test('the template digest matches PeriocularTemplates::digest() on the server', () => {
    // php artisan tinker: PeriocularTemplates::digest(['indices' => [3, 17, 512], 'commitment' => 'a1b2c3'])
    assert.equal(
        templateDigest({ indices: [3, 17, 512], commitment: 'a1b2c3' }),
        'd507044e1de7cf6785d0d8a2577d181edaf707992030f1180d1f9f48d2cbd98c',
    );
});

test('helper data stays small and contains no raw feature values', () => {
    assert.ok(JSON.stringify(helper).length < 32000);
    assert.deepEqual(Object.keys(helper).sort(), ['check', 'salt', 'templates']);
    assert.deepEqual(Object.keys(helper.templates[0]).sort(), [
        'codeLength', 'commitment', 'indices', 'label', 'projectionCount', 'projectionSeed', 'scheme', 'secretBits',
    ]);
});
