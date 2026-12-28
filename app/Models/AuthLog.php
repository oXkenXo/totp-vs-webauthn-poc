<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuthLog extends Model
{
    protected $fillable = [
        'user_id',
        'email_attempted',
        'method',
        'status',
        'detail',
        'scenario',
        'duration_ms',
        'total_ms',
        'bit_errors',
        'code_length',
        'ber',
        'ip_address',
        'user_agent',
        'matched_user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The account that the refused eyes already belong to (detail "duplicate_face"). */
    public function matchedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_user_id');
    }

    /**
     * @param  ?int  $durationMs  For the eyes only the scan, for the other methods the whole login.
     * @param  ?int  $totalMs  From opening the login page until the result, when that is not $durationMs.
     */
    public static function record(
        Request $request,
        string $method,
        string $status,
        ?User $user = null,
        ?int $durationMs = null,
        ?string $detail = null,
        ?int $bitErrors = null,
        ?int $codeLength = null,
        ?string $scenario = null,
        ?int $totalMs = null,
    ): self {
        $hasBer = $bitErrors !== null && $codeLength !== null && $codeLength > 0 && $bitErrors <= $codeLength;

        return self::create([
            'user_id' => $user?->id,
            'email_attempted' => $user?->email ?? $request->input('email'),
            'method' => $method,
            'status' => $status,
            'detail' => $detail,
            'scenario' => $scenario,
            'duration_ms' => $durationMs,
            'total_ms' => $totalMs ?? $durationMs,
            'bit_errors' => $hasBer ? $bitErrors : null,
            'code_length' => $hasBer ? $codeLength : null,
            'ber' => $hasBer ? round($bitErrors / $codeLength, 6) : null,
            'ip_address' => $request->ip(),
            // Unlike SQLite, MySQL refuses values longer than the column.
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
        ]);
    }
}
