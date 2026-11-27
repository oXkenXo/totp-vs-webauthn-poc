<?php

namespace App\Services;

/**
 * Rules for the fuzzy-extractor templates in periocular helper data. Every template locks the same
 * secret: enrollment stores one per condition (e.g. with and without glasses), and successful
 * logins in new conditions add learned templates ("adapt-N"), replacing the oldest learned one when
 * the account is full. Enrollment templates are never replaced.
 */
class PeriocularTemplates
{
    public const MAX_TEMPLATES = 4;

    public const MAX_ENROLLED = 2;

    public const ADAPTIVE_PREFIX = 'adapt-';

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
            "{$prefix}.repetition" => ['required', 'integer', 'min:1', 'max:31'],
            "{$prefix}.indices" => ['required', 'list', 'max:8192'],
            "{$prefix}.indices.*" => ['integer', 'min:0'],
            "{$prefix}.commitment" => ['required', 'string', 'regex:/^[0-9a-f]+$/'],
        ];
    }

    /**
     * @param  array{secretBits: int, repetition: int, projectionCount: int, indices: list<int>, commitment: string}  $template
     */
    public static function isConsistent(array $template): bool
    {
        $codeLength = $template['secretBits'] * $template['repetition'];

        return count($template['indices']) === $codeLength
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
     * Adds a learned template as the next "adapt-N", replacing the oldest learned one when full.
     *
     * @param  list<array<string, mixed>>  $templates
     * @param  array<string, mixed>  $template
     * @return array{templates: list<array<string, mixed>>, label: string, replaced: ?string}|null Null when the account is full of enrollment templates.
     */
    public static function addLearned(array $templates, array $template): ?array
    {
        $learned = array_values(array_filter(
            array_column($templates, 'label'),
            fn (string $label): bool => str_starts_with($label, self::ADAPTIVE_PREFIX),
        ));
        $next = 1 + array_reduce($learned, fn (int $max, string $label): int => max($max, (int) substr($label, strlen(self::ADAPTIVE_PREFIX))), 0);
        $replaced = null;

        if (count($templates) >= self::MAX_TEMPLATES) {
            if ($learned === []) {
                return null;
            }

            // Labels count up, so the lowest number is the oldest learned template.
            usort($learned, fn (string $a, string $b): int => (int) substr($a, strlen(self::ADAPTIVE_PREFIX)) <=> (int) substr($b, strlen(self::ADAPTIVE_PREFIX)));
            $replaced = $learned[0];
            $templates = array_values(array_filter($templates, fn (array $t): bool => $t['label'] !== $replaced));
        }

        $label = self::ADAPTIVE_PREFIX.$next;
        $templates[] = ['label' => $label] + $template;

        return ['templates' => $templates, 'label' => $label, 'replaced' => $replaced];
    }
}
