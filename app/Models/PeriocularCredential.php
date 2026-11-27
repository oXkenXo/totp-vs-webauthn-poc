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

    /** Human-readable conditions, e.g. "pakai & tanpa kacamata, 2 kondisi dipelajari dari login". */
    public function conditionsDescription(): string
    {
        $labels = array_column($this->helper_data['templates'] ?? [], 'label');
        $learned = count(array_filter($labels, fn (string $label): bool => str_starts_with($label, PeriocularTemplates::ADAPTIVE_PREFIX)));
        $enrolled = in_array('glasses', $labels, true) && in_array('no-glasses', $labels, true)
            ? 'pakai & tanpa kacamata'
            : 'satu kondisi';

        return $learned > 0 ? "{$enrolled}, {$learned} kondisi dipelajari dari login" : $enrolled;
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
