<?php

namespace App\Services;

use App\Models\PeriocularCredential;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

/**
 * Finds out whether newly enrolled eyes already belong to another account, so one face gets one
 * account on every device. For this the browser sends the eyes' projections (numbers, no image)
 * at enrollment and with every added recording. They are compared in memory and must never be stored or logged: together with
 * helper data they unlock an account's secret, leaving only the PIN.
 */
class PeriocularMatcher
{
    /**
     * The only version of the eye features that is accepted, equal to the one in
     * resources/js/periocular/features.js (a JavaScript test compares them). Eyes of different versions
     * cannot be compared, so a browser that could name its own version would avoid the check.
     */
    public const MODEL_VERSION = 'fusion-v2-whitened512-13664dd7b296b2ff';

    /** Must equal fuzzyExtractor in resources/js/periocular/config.js. */
    private const SCHEME = 'simhash-hadamard-rs-v3';

    /**
     * Agreement above which other eyes are pointed out to the admin. On LFW photos it finds about half of
     * the same faces that the strict check misses, and wrongly points out about 1 in 150 other faces.
     */
    private const SIMILAR_AGREEMENT = 0.34;

    /** Must equal liveness.minSameFaceSimilarity in config.js. */
    private const SAME_FACE_SIMILARITY = 0.2;

    private const PROJECTION_COUNT = 8192;

    private const PROJECTION_SEED = 20261119;

    public function __construct(private PeriocularErrorCorrection $code) {}

    /**
     * Rule for one set of projections: base64 of 8192 little-endian 16-bit integers.
     *
     * @return list<string>
     */
    public static function rule(): array
    {
        return ['required', 'string', 'size:'.(4 * (int) ceil(2 * self::PROJECTION_COUNT / 3)), 'regex:#^[A-Za-z0-9+/]+={0,2}$#'];
    }

    /**
     * Whether every template was really made from the projections sent with it, so a changed browser
     * cannot have other eyes compared than the ones it enrolls.
     *
     * @param  list<string>  $projections  One per template, in the same order.
     * @param  array{salt: string, check: string, templates: list<array<string, mixed>>}  $helper
     */
    public function belongTogether(array $projections, array $helper): bool
    {
        if (count($projections) !== count($helper['templates'])) {
            return false;
        }

        foreach ($helper['templates'] as $i => $template) {
            if (! $this->opens($this->unpack($projections[$i]), ['templates' => [$template]] + $helper)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the conditions enrolled together (with and without glasses) can be of one person, so two
     * people cannot share an account.
     *
     * @param  list<string>  $projections
     */
    public function areOnePerson(array $projections): bool
    {
        $first = $this->unpack($projections[0]);

        foreach (array_slice($projections, 1) as $other) {
            if ($this->similarity($first, $this->unpack($other)) < self::SAME_FACE_SIMILARITY) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every scan opens the account's current enrollment, so nobody else's eyes are added to it.
     *
     * @param  list<string>  $projections
     * @param  array{salt: string, check: string, templates: list<array<string, mixed>>}  $helper
     */
    public function openAccount(array $projections, array $helper): bool
    {
        foreach ($projections as $scan) {
            if (! $this->opens($this->unpack($scan), $helper)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Another user's enrollment that these eyes open: approved, or still waiting for an admin. One whose
     * code ran out can never be approved, so it must not keep the real owner of the eyes out.
     *
     * @param  list<string>  $projections
     */
    public function findOtherAccount(array $projections, User $user): ?PeriocularCredential
    {
        $scans = array_map($this->unpack(...), $projections);

        foreach ($this->othersThan($user) as $credential) {
            foreach ($scans as $scan) {
                if ($this->opens($scan, $credential->helper_data)) {
                    return $credential;
                }
            }
        }

        return null;
    }

    /**
     * The other account with the most similar eyes, when they are close enough to ask an admin to compare
     * the two people. For eyes that findOtherAccount() did not recognise, for example in other light.
     *
     * @param  list<string>  $projections
     */
    public function findSimilarAccount(array $projections, User $user): ?PeriocularCredential
    {
        $scans = array_map($this->unpack(...), $projections);
        $closest = null;
        $highest = self::SIMILAR_AGREEMENT;

        foreach ($this->othersThan($user) as $credential) {
            foreach ($scans as $scan) {
                foreach (array_filter($credential->helper_data['templates'], $this->isComparable(...)) as $template) {
                    $agreement = $this->code->agreement($this->softBits($scan, $template));

                    if ($agreement >= $highest) {
                        $highest = $agreement;
                        $closest = $credential;
                    }
                }
            }
        }

        return $closest;
    }

    /**
     * @return LazyCollection<int, PeriocularCredential>
     */
    private function othersThan(User $user): LazyCollection
    {
        return PeriocularCredential::where('user_id', '!=', $user->id)
            ->where('model_version', self::MODEL_VERSION)
            ->where(fn (Builder $query) => $query->whereNotNull('approved_at')->orWhere('approval_code_expires_at', '>', now()))
            ->lazyById(50);
    }

    /**
     * @param  array<string, mixed>  $template
     */
    private function isComparable(array $template): bool
    {
        return ($template['scheme'] ?? null) === self::SCHEME
            && $template['projectionSeed'] === self::PROJECTION_SEED
            && $template['projectionCount'] === self::PROJECTION_COUNT
            && count($template['indices']) === PeriocularErrorCorrection::CODE_LENGTH;
    }

    /**
     * Cosine similarity: 1 for identical eyes, about 0 for unrelated ones.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    private function similarity(array $a, array $b): float
    {
        $dot = fn (array $x, array $y): float => array_sum(array_map(fn (int $v, int $w): int => $v * $w, $x, $y));

        return $dot($a, $b) / max(sqrt($dot($a, $a) * $dot($b, $b)), 1);
    }

    /**
     * Same decision as reproduce() in fuzzy-extractor.js: each template, then all of them together.
     *
     * @param  list<int>  $scan
     * @param  array{salt: string, check: string, templates: list<array<string, mixed>>}  $helper
     */
    private function opens(array $scan, array $helper): bool
    {
        $sum = [];
        $used = 0;

        foreach ($helper['templates'] as $template) {
            if (! $this->isComparable($template)) {
                continue;
            }

            $soft = $this->softBits($scan, $template);

            if ($this->isSecret($this->code->decode($soft), $helper)) {
                return true;
            }

            $sum = $used++ === 0 ? $soft : array_map(fn (int $a, int $b): int => $a + $b, $sum, $soft);
        }

        return $used > 1 && $this->isSecret($this->code->decode($sum), $helper);
    }

    /**
     * @param  array{salt: string, check: string}  $helper
     */
    private function isSecret(?string $secret, array $helper): bool
    {
        return $secret !== null
            && hash_equals($helper['check'], substr(hash_hmac('sha256', $secret, hex2bin($helper['salt'])), 0, 32));
    }

    /**
     * Positive where the commitment XOR the scan's bit is 0.
     *
     * @param  list<int>  $scan
     * @param  array{indices: list<int>, commitment: string}  $template
     * @return list<int>
     */
    private function softBits(array $scan, array $template): array
    {
        $commitment = array_values(unpack('C*', hex2bin($template['commitment'])));
        $soft = [];

        foreach ($template['indices'] as $i => $index) {
            $value = $scan[$index];
            $soft[] = ($commitment[$i >> 3] >> ($i & 7)) & 1 ? $value : -$value;
        }

        return $soft;
    }

    /**
     * @return list<int>
     */
    private function unpack(string $projections): array
    {
        return array_map(
            fn (int $value): int => $value > 32767 ? $value - 65536 : $value,
            array_values(unpack('v*', base64_decode($projections))),
        );
    }
}
