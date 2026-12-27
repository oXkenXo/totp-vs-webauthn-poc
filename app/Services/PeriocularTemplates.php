<?php

namespace App\Services;

/**
 * Rules for the fuzzy-extractor templates in periocular helper data. Every template locks the same
 * secret: enrollment stores one per condition (e.g. with and without glasses), the user can record
 * more sessions in other light or on other days ("session-N"), and successful logins in new
 * conditions add learned templates ("adapt-N"). When the account is full the oldest learned template
 * makes way; the ones recorded on purpose are never replaced.
 */
class PeriocularTemplates
{
    public const MAX_TEMPLATES = 4;

    public const MAX_ENROLLED = 2;

    public const ADAPTIVE_PREFIX = 'adapt-';

    public const SESSION_PREFIX = 'session-';

    /** What the browser may ask to add, with the label each kind gets. */
    public const PREFIXES = ['adapt' => self::ADAPTIVE_PREFIX, 'session' => self::SESSION_PREFIX];

    /**
     * Validation rules for one template. Every field needs its own rule: validated() silently drops
     * nested keys that have none, and the browser cannot decode a template without all of them.
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix): array
    {
        return [
            "{$prefix}.scheme" => ['required', 'string', 'max:64'],
            "{$prefix}.projectionSeed" => ['required', 'integer'],
            "{$prefix}.projectionCount" => ['required', 'integer', 'min:1', 'max:8192'],
            "{$prefix}.secretBits" => ['required', 'integer', 'min:64', 'max:512', 'multiple_of:8'],
            // Bits in the commitment; one feature bit (index) per bit.
            "{$prefix}.codeLength" => ['required', 'integer', 'min:64', 'max:8192'],
            "{$prefix}.indices" => ['required', 'list', 'max:8192'],
            "{$prefix}.indices.*" => ['integer', 'min:0'],
            "{$prefix}.commitment" => ['required', 'string', 'regex:/^[0-9a-f]+$/'],
        ];
    }

    /**
     * @param  array{secretBits: int, codeLength: int, projectionCount: int, indices: list<int>, commitment: string}  $template
     */
    public static function isConsistent(array $template): bool
    {
        $codeLength = $template['codeLength'];

        return $codeLength >= $template['secretBits']
            && count($template['indices']) === $codeLength
            && $codeLength <= $template['projectionCount']
            && max($template['indices']) < $template['projectionCount']
            && strlen($template['commitment']) === (int) ceil($codeLength / 8) * 2;
    }

    /**
     * Templates lock one secret, so they must agree on its length.
     *
     * @param  list<array{secretBits: int}>  $templates
     */
    public static function shareSecretLength(array $templates): bool
    {
        return count(array_unique(array_column($templates, 'secretBits'))) === 1;
    }

    /**
     * Fingerprint of a template's content, signed together with it. Same as templateDigest() in
     * resources/js/periocular/fuzzy-extractor.js.
     *
     * @param  array{indices: list<int>, commitment: string}  $template
     */
    public static function digest(array $template): string
    {
        return hash('sha256', implode(',', $template['indices']).':'.$template['commitment']);
    }

    /**
     * Adds a template under the next free number of its kind, replacing the oldest learned one when full.
     *
     * @param  list<array<string, mixed>>  $templates
     * @param  array<string, mixed>  $template
     * @param  key-of<self::PREFIXES>  $kind
     * @return array{templates: list<array<string, mixed>>, label: string, replaced: ?string}|null Null when the account is full of templates recorded on purpose.
     */
    public static function add(array $templates, array $template, string $kind): ?array
    {
        $prefix = self::PREFIXES[$kind];
        $label = $prefix.(1 + max([0, ...self::numbers($templates, $prefix)]));
        $replaced = null;

        if (count($templates) >= self::MAX_TEMPLATES) {
            $learned = self::numbers($templates, self::ADAPTIVE_PREFIX);

            if ($learned === []) {
                return null;
            }

            // Numbers count up, so the lowest is the oldest learned template.
            $replaced = self::ADAPTIVE_PREFIX.min($learned);
            $templates = array_values(array_filter($templates, fn (array $t): bool => $t['label'] !== $replaced));
        }

        $templates[] = ['label' => $label] + $template;

        return ['templates' => $templates, 'label' => $label, 'replaced' => $replaced];
    }

    /**
     * How many more sessions the user can record; learned templates make way for them.
     *
     * @param  list<array<string, mixed>>  $templates
     */
    public static function remainingSessions(array $templates): int
    {
        return self::MAX_TEMPLATES - count($templates) + count(self::numbers($templates, self::ADAPTIVE_PREFIX));
    }

    /**
     * The numbers in use for one kind of label.
     *
     * @param  list<array<string, mixed>>  $templates
     * @return list<int>
     */
    public static function numbers(array $templates, string $prefix): array
    {
        $labels = array_filter(array_column($templates, 'label'), fn (string $label): bool => str_starts_with($label, $prefix));

        return array_values(array_map(fn (string $label): int => (int) substr($label, strlen($prefix)), $labels));
    }
}
