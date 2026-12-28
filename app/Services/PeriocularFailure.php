<?php

namespace App\Services;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Reasons the browser may report when a scan failed before it could produce a signature.
 * They are logged so failed attempts (false rejects, blocked attacks) show up in the research data.
 */
class PeriocularFailure
{
    public const REASONS = ['not_recognized', self::LIVENESS, 'no_face', 'camera_error', 'virtual_camera', 'poor_capture'];

    public const LIVENESS = 'liveness_failed';

    /** Which part of the movement challenge stopped a 'liveness_failed' attempt. */
    public const CAUSES = ['timeout', 'wrong_movement', 'not_centered', 'flat', 'face_changed'];

    public const ACTIONS = ['left', 'right', 'up', 'down', 'blink'];

    /** Missed movement challenges a scan may recover from: `liveness.attempts` in config.js, minus one. */
    public const MAX_RETRIES = 2;

    /**
     * Causes of the movement challenges missed before a scan succeeded.
     *
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public static function retryRules(): array
    {
        return [
            'retries' => ['nullable', 'list', 'max:'.self::MAX_RETRIES],
            'retries.*' => ['string', Rule::in(self::CAUSES)],
        ];
    }

    /**
     * Adds those causes to the log detail of a successful scan, e.g. "template:default redo:timeout".
     *
     * @param  array{retries?: list<string>|null}  $validated
     */
    public static function withRetries(?string $detail, array $validated): ?string
    {
        $retries = implode(',', $validated['retries'] ?? []);

        return $retries === '' ? $detail : trim("{$detail} redo:{$retries}");
    }

    /**
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public static function rules(string $requirement = 'required'): array
    {
        return [
            'failure' => ['nullable', $requirement, Rule::in(self::REASONS)],
            'liveness' => ['nullable', 'array:cause,asked,seen,value'],
            'liveness.cause' => ['required_with:liveness', Rule::in(self::CAUSES)],
            'liveness.asked' => ['nullable', Rule::in(self::ACTIONS)],
            'liveness.seen' => ['nullable', Rule::in(self::ACTIONS)],
            'liveness.value' => ['nullable', 'numeric', 'between:0,10'],
        ];
    }

    /**
     * The failure reason, plus the cause and the measurement for a failed movement challenge,
     * e.g. "liveness_failed:wrong_movement:left>right:0.231" (asked left, turned right).
     *
     * @param  array{failure: string, liveness?: array{cause: string, asked?: ?string, seen?: ?string, value?: int|float|string|null}|null}  $validated
     */
    public static function detail(array $validated): string
    {
        $liveness = $validated['liveness'] ?? null;

        if ($validated['failure'] !== self::LIVENESS || $liveness === null) {
            return $validated['failure'];
        }

        $movement = implode('>', array_filter([$liveness['asked'] ?? null, $liveness['seen'] ?? null]));
        $value = isset($liveness['value']) ? sprintf('%.3F', $liveness['value']) : null;

        return implode(':', array_filter([self::LIVENESS, $liveness['cause'], $movement, $value], fn (?string $part): bool => $part !== null && $part !== ''));
    }
}
