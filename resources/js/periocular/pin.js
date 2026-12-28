// The server never sees the PIN, so only the browser can refuse one that is easy to guess.

/** What is wrong with a new PIN, or null when it is acceptable. */
export function pinProblem(pin) {
    if (!/^\d{6,12}$/.test(pin)) {
        return 'PIN harus 6–12 digit angka.';
    }

    const steps = new Set([...pin].slice(1).map((digit, i) => (Number(digit) - Number(pin[i]) + 10) % 10));
    const [step] = steps;
    // All the same digit (111111), or counting up or down (123456, 987654).
    const isSequence = steps.size === 1 && [0, 1, 9].includes(step);
    // A short part repeated: 121212, 123123.
    const isRepeated = [2, 3].some((length) => pin === pin.slice(0, length).repeat(Math.ceil(pin.length / length)).slice(0, pin.length));

    return isSequence || isRepeated ? 'PIN terlalu mudah ditebak. Jangan pakai angka berurutan atau berulang.' : null;
}
