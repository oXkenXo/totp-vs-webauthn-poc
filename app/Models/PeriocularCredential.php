<?php

namespace App\Models;

use App\Services\PeriocularMatcher;
use App\Services\PeriocularTemplates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PeriocularCredential extends Model
{
    /** How long after the scan an admin can still approve it. */
    public const APPROVAL_CODE_MINUTES = 15;

    protected $fillable = [
        'user_id',
        'public_key',
        'helper_data',
        'model_version',
        'last_used_at',
        'approval_code',
        'approval_code_expires_at',
        'approved_at',
        'approved_by',
        'similar_user_id',
    ];

    /** Raised to end the trust of every device that holds an older one; see PeriocularDevice. */
    protected $attributes = ['device_version' => 0];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Another account with eyes that look alike, for the admin to compare. */
    public function similarUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'similar_user_id');
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function hasCurrentModel(): bool
    {
        return $this->model_version === PeriocularMatcher::MODEL_VERSION;
    }

    public function hasActiveApprovalCode(): bool
    {
        return $this->approval_code !== null && $this->approval_code_expires_at?->isFuture() === true;
    }

    /**
     * Attributes of a new or replaced enrollment: it waits for an admin again.
     *
     * @return array<string, mixed>
     */
    public static function awaitingApproval(): array
    {
        return [
            'approval_code' => str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT),
            'approval_code_expires_at' => now()->addMinutes(self::APPROVAL_CODE_MINUTES),
            'approved_at' => null,
            'approved_by' => null,
        ];
    }

    /** Human-readable conditions, e.g. "pakai & tanpa kacamata, 1 rekaman tambahan, 1 kondisi dipelajari dari login". */
    public function conditionsDescription(): string
    {
        $templates = $this->helper_data['templates'] ?? [];
        $labels = array_column($templates, 'label');
        $sessions = count(PeriocularTemplates::numbers($templates, PeriocularTemplates::SESSION_PREFIX));
        $learned = count(PeriocularTemplates::numbers($templates, PeriocularTemplates::ADAPTIVE_PREFIX));

        return implode(', ', array_filter([
            in_array('glasses', $labels, true) && in_array('no-glasses', $labels, true) ? 'pakai & tanpa kacamata' : 'satu kondisi',
            $sessions > 0 ? "{$sessions} rekaman tambahan" : null,
            $learned > 0 ? "{$learned} kondisi dipelajari dari login" : null,
        ]));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'helper_data' => 'array',
            'last_used_at' => 'datetime',
            'approval_code_expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'device_version' => 'integer',
        ];
    }
}
