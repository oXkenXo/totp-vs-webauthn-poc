<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RegisterController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower($request->input('email'))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'nim' => ['required', 'string', 'max:20', 'unique:users,nim'],
            'prodi' => ['required', 'string', 'max:255'],
            'kelas' => ['required', 'string', 'max:20'],
            // Emails are not verified, so an admin's address must not be free for anyone to register. The
            // admin registers before the address is listed; the message is the one for a taken email.
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email', Rule::notIn(config('auth.admin_emails'))],
            'password' => ['required', 'confirmed', 'min:8'],
        ], ['email.not_in' => __('validation.unique', ['attribute' => 'email'])]);

        $user = User::create([
            ...$validated,
            'password' => Hash::make($validated['password']),
        ]);

        event(new Registered($user));

        Auth::login($user);
        $request->session()->passwordConfirmed();

        return redirect()->route('dashboard')->with('status', 'Akun berhasil dibuat. Aktifkan TOTP atau Passkey di menu Akun untuk mencoba metode login yang berbeda.');
    }
}
