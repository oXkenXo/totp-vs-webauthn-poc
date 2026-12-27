<?php

namespace App\Models;

use App\Services\PeriocularTemplates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PeriocularCredential extends Model
{
    protected $fillable = [
        'user_id',
        'public_key',
        'helper_data',
        'model_version',
        'last_used_at',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
        ];
    }
}
