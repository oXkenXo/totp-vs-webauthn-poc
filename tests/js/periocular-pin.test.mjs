// Checks which new PINs are refused. Run with: npm run test:periocular
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pinProblem } from '../../resources/js/periocular/pin.js';

test('PINs that are easy to guess are refused', () => {
    for (const pin of ['111111', '123456', '654321', '567890', '121212', '123123', '12345', '12345a', '1234567890123']) {
        assert.ok(pinProblem(pin), pin);
    }
});

test('other PINs are accepted', () => {
    for (const pin of ['204918', '112233', '135790', '80417352']) {
        assert.equal(pinProblem(pin), null, pin);
    }
});
