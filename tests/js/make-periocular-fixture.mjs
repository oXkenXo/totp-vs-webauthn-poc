// Writes tests/Fixtures/periocular-eyes.json.gz: synthetic eyes enrolled by the real browser code, so the
// PHP tests check that the server recognises them the same way. Run again after changing the code or
// projections: node tests/js/make-periocular-fixture.mjs
import { writeFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

globalThis.window = { location: { origin: 'https://example.test' } };
const { addTemplate, enroll, packProjections, reproduce } = await import('../../resources/js/periocular/fuzzy-extractor.js');

let seed = 21;
const rand = () => ((seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648);
const gauss = () => Math.sqrt(-2 * Math.log(rand() || 1e-9)) * Math.cos(2 * Math.PI * rand());
const person = () => Array.from({ length: 512 }, gauss);
const scans = (base, count, noise) =>
    Array.from({ length: count }, () => {
        const v = base.map((x) => x + noise * gauss());
        const n = Math.hypot(...v);

        return Float32Array.from(v, (x) => x / n);
    });
const enrolled = (base, noise) => {
    const features = scans(base, 20, noise);
    const { helper, secret } = enroll([{ label: 'default', features }]);

    return { helper, secret, projections: packProjections(features) };
};

const alice = person();
// The same eyes in other light: a lasting change on top of the noise.
const aliceElsewhere = alice.map((x) => x + 2.2 * gauss());
const first = enrolled(alice, 0.5);
const again = enrolled(aliceElsewhere, 0.5);
const bob = person();
const other = enrolled(bob, 0.5);
const { bitErrors } = reproduce(scans(aliceElsewhere, 20, 0.5), first.helper).attempts[0];
const recorded = scans(
    bob.map((x) => x + 1.5 * gauss()),
    20,
    0.5,
);
const stranger = scans(person(), 20, 0.5);
const { label, ...session } = addTemplate(other.secret, 'session', recorded);

console.info(`same eyes in other light: ${bitErrors} of 4096 bits wrong`);

const fixture = {
    alice: { helper: first.helper, projections: first.projections },
    aliceAgain: { helper: again.helper, projections: again.projections },
    bob: { helper: other.helper, projections: other.projections },
    // Alice's eyes recorded as an extra session of Bob's account.
    aliceInBobsAccount: (({ label: _, ...template }) => ({ template, projections: first.projections }))(
        addTemplate(other.secret, 'session', scans(alice, 20, 0.5)),
    ),
    bobsNewSession: { template: session, projections: packProjections(recorded) },
    // Someone without an account, recorded with Bob's secret.
    strangerInBobsAccount: (({ label: _, ...template }) => ({ template, projections: packProjections(stranger) }))(
        addTemplate(other.secret, 'session', stranger),
    ),
};

// Alice's eyes in light so different that they no longer open her enrollment: only pointed out to the admin.
for (let change = 2.6; !fixture.aliceBarely; change += 0.1) {
    const barely = alice.map((x) => x + change * gauss());

    if (!reproduce(scans(barely, 20, 0.5), first.helper).secret) {
        const { helper, projections } = enrolled(barely, 0.5);
        fixture.aliceBarely = { helper, projections };
        console.info(`not recognised from a change of ${change.toFixed(1)}`);
    }
}

writeFileSync(new URL('../Fixtures/periocular-eyes.json.gz', import.meta.url), gzipSync(JSON.stringify(fixture)));
