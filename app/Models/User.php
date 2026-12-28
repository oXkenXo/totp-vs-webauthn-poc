<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laragear\WebAuthn\Contracts\WebAuthnAuthenticatable;
use Laragear\WebAuthn\WebAuthnAuthentication;

#[Fillable(['name', 'email', 'password', 'nim', 'prodi', 'kelas', 'totp_secret', 'totp_enabled'])]
#[Hidden(['password', 'remember_token', 'totp_secret', 'totp_last_timestep'])]
class User extends Authenticatable implements WebAuthnAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, WebAuthnAuthentication;

    public function authLogs(): HasMany
    {
        return $this->hasMany(AuthLog::class);
    }

    public function periocularCredential(): HasOne
    {
        return $this->hasOne(PeriocularCredential::class);
    }

    /**
     * The account a typed email belongs to, whatever its capitals. An exact match comes first, for old
     * accounts whose emails differ only in capitals and so could not both be made lowercase.
     */
    public static function findByEmail(string $email): ?self
    {
        return self::where('email', $email)->first() ?? self::where('email', Str::lower($email))->first();
    }

    /** Takes as long for an unknown account as for a wrong password, so the time does not reveal which it was. */
    public static function passwordMatches(?self $user, #[\SensitiveParameter] string $password): bool
    {
        if ($user === null) {
            Hash::make('unknown account');

            return false;
        }

        return Hash::check($password, $user->password);
    }

    /** Admins are named in the ADMIN_EMAILS setting, which is read as lowercase, like emails are stored. */
    public function isAdmin(): bool
    {
        return in_array($this->email, config('auth.admin_emails'), true);
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value): string => Str::lower($value));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'totp_enabled' => 'boolean',
            'periocular_needs_admin' => 'boolean',
            'totp_secret' => 'encrypted',
            'totp_last_timestep' => 'integer',
        ];
    }
}
