<?php

namespace App\Services;

/**
 * Decoder of the fuzzy extractor's code, the same as resources/js/periocular/error-correction.js:
 * a 16-byte secret, Reed-Solomon coded to 32 bytes, each stored as a 128-bit Hadamard block. The
 * server only needs it to find out whether newly enrolled eyes already belong to another account.
 */
class PeriocularErrorCorrection
{
    public const CODE_LENGTH = self::CODE_BYTES * self::BLOCK_BITS;

    private const DATA_BYTES = 16;

    private const CODE_BYTES = 32;

    private const PARITY_BYTES = self::CODE_BYTES - self::DATA_BYTES;

    private const BLOCK_BITS = 128;

    /** @var list<int> */
    private array $exp = [];

    /** @var array<int, int> */
    private array $log = [0 => 0];

    public function __construct()
    {
        // Arithmetic on bytes as elements of GF(256), through logarithm tables.
        for ($i = 0, $value = 1; $i < 255; $i++) {
            $this->exp[$i] = $value;
            $this->log[$value] = $i;
            $value = ($value << 1) ^ ($value & 128 ? 0x11D : 0);
        }

        $this->exp = [...$this->exp, ...$this->exp];
    }

    /**
     * @param  list<int|float>  $soft  One number per code bit: positive for 0, negative for 1, larger when surer.
     * @return string|null The 16 secret bytes, or null when there are too many errors.
     */
    public function decode(array $soft): ?string
    {
        $received = [];

        for ($block = 0; $block < self::CODE_BYTES; $block++) {
            $received[] = $this->nearestByte(array_slice($soft, $block * self::BLOCK_BITS, self::BLOCK_BITS));
        }

        $corrected = $this->reedSolomonDecode($received);

        return $corrected === null ? null : pack('C*', ...array_slice($corrected, 0, self::DATA_BYTES));
    }

    /**
     * How well the numbers fit the nearest possible bytes, from 0 to 1. Measurable without knowing the
     * secret, so it also says something about eyes that are too different to decode.
     *
     * @param  list<int|float>  $soft
     */
    public function agreement(array $soft): float
    {
        $agreement = 0;

        for ($block = 0; $block < self::CODE_BYTES; $block++) {
            $scores = $this->hadamard(array_slice($soft, $block * self::BLOCK_BITS, self::BLOCK_BITS));
            $agreement += max(max($scores), -min($scores));
        }

        return $agreement / max(array_sum(array_map(abs(...), $soft)), 1);
    }

    /**
     * Fast Hadamard transform: entry p becomes the agreement with pattern p.
     *
     * @param  list<int|float>  $scores
     * @return list<int|float>
     */
    private function hadamard(array $scores): array
    {
        for ($half = 1; $half < self::BLOCK_BITS; $half *= 2) {
            for ($start = 0; $start < self::BLOCK_BITS; $start += 2 * $half) {
                for ($i = $start; $i < $start + $half; $i++) {
                    $a = $scores[$i];
                    $b = $scores[$i + $half];
                    $scores[$i] = $a + $b;
                    $scores[$i + $half] = $a - $b;
                }
            }
        }

        return $scores;
    }

    /**
     * @param  list<int|float>  $scores
     */
    private function nearestByte(array $scores): int
    {
        $scores = $this->hadamard($scores);
        $best = 0;

        foreach ($scores as $pattern => $score) {
            if (abs($score) > abs($scores[$best])) {
                $best = $pattern;
            }
        }

        return $best | ($scores[$best] < 0 ? 128 : 0);
    }

    /**
     * @param  list<int>  $received
     * @return list<int>|null Null when more than 8 bytes are wrong.
     */
    private function reedSolomonDecode(array $received): ?array
    {
        $syndrome = $this->syndromes($received);

        if (array_filter($syndrome) === []) {
            return $received;
        }

        // Berlekamp-Massey: the shortest polynomial whose roots mark the wrong positions.
        $locator = [1];
        $previous = [1];
        $errors = 0;
        $gap = 1;
        $previousDiscrepancy = 1;

        for ($n = 0; $n < self::PARITY_BYTES; $n++) {
            $discrepancy = $syndrome[$n];

            for ($i = 1; $i <= $errors; $i++) {
                $discrepancy ^= $this->multiply($locator[$i] ?? 0, $syndrome[$n - $i]);
            }

            if ($discrepancy === 0) {
                $gap++;

                continue;
            }

            $factor = $this->divide($discrepancy, $previousDiscrepancy);
            $updated = [];

            for ($i = 0, $length = max(count($locator), count($previous) + $gap); $i < $length; $i++) {
                $updated[] = ($locator[$i] ?? 0) ^ $this->multiply($factor, $previous[$i - $gap] ?? 0);
            }

            if (2 * $errors <= $n) {
                $previous = $locator;
                $previousDiscrepancy = $discrepancy;
                $errors = $n + 1 - $errors;
                $gap = 1;
            } else {
                $gap++;
            }

            $locator = $updated;
        }

        if ($errors > self::PARITY_BYTES / 2) {
            return null;
        }

        // Forney: how much to change each wrong byte.
        $evaluator = [];

        for ($i = 0; $i < self::PARITY_BYTES; $i++) {
            $sum = 0;

            for ($j = 0; $j <= $i; $j++) {
                $sum ^= $this->multiply($syndrome[$j], $locator[$i - $j] ?? 0);
            }

            $evaluator[] = $sum;
        }

        $derivative = [];

        foreach (array_slice($locator, 1) as $i => $coefficient) {
            $derivative[] = $i % 2 === 0 ? $coefficient : 0;
        }

        $corrected = $received;
        $found = 0;

        for ($position = 0; $position < self::CODE_BYTES; $position++) {
            $power = self::CODE_BYTES - 1 - $position;
            $inverse = $this->exp[(255 - $power) % 255];

            if ($this->evaluate($locator, $inverse) !== 0) {
                continue;
            }

            $slope = $this->evaluate($derivative, $inverse);

            if ($slope === 0) {
                return null;
            }

            $corrected[$position] ^= $this->multiply($this->exp[$power], $this->divide($this->evaluate($evaluator, $inverse), $slope));
            $found++;
        }

        return $found === $errors && array_filter($this->syndromes($corrected)) === [] ? $corrected : null;
    }

    /**
     * @param  list<int>  $codeword
     * @return list<int>
     */
    private function syndromes(array $codeword): array
    {
        $syndromes = [];

        for ($i = 0; $i < self::PARITY_BYTES; $i++) {
            $sum = 0;

            foreach ($codeword as $byte) {
                $sum = $this->multiply($sum, $this->exp[$i]) ^ $byte;
            }

            $syndromes[] = $sum;
        }

        return $syndromes;
    }

    /**
     * Value of a polynomial (lowest power first) at $x.
     *
     * @param  list<int>  $polynomial
     */
    private function evaluate(array $polynomial, int $x): int
    {
        $sum = 0;

        foreach (array_reverse($polynomial) as $coefficient) {
            $sum = $this->multiply($sum, $x) ^ $coefficient;
        }

        return $sum;
    }

    private function multiply(int $a, int $b): int
    {
        return $a !== 0 && $b !== 0 ? $this->exp[$this->log[$a] + $this->log[$b]] : 0;
    }

    private function divide(int $a, int $b): int
    {
        return $a !== 0 ? $this->exp[$this->log[$a] + 255 - $this->log[$b]] : 0;
    }
}
