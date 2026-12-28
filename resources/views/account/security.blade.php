<x-layout title="Keamanan Akun">
    <div class="mb-4">
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-400 hover:underline">&larr; Kembali ke Dashboard</a>
    </div>

    <h1 class="mb-6 text-lg font-semibold text-brand-700">Keamanan Akun</h1>

    <div class="grid gap-6 md:grid-cols-2">
        <div class="rounded-lg border bg-white p-6 shadow-sm">
            <h2 class="mb-1 font-semibold text-gray-700">TOTP (Authenticator App)</h2>
            @if (auth()->user()->totp_enabled)
                <p class="mb-4 text-sm text-green-600">Aktif &mdash; login akan meminta kode TOTP setelah password.</p>
                <form method="POST" action="{{ route('account.totp.disable') }}" onsubmit="return confirm('Nonaktifkan TOTP?')">
                    @csrf @method('DELETE')
                    <button class="rounded border border-red-700 px-4 py-1.5 text-sm text-red-700 hover:bg-red-50">Nonaktifkan TOTP</button>
                </form>
            @else
                <p class="mb-4 text-sm text-gray-500">Belum aktif. Aktifkan untuk menambah langkah verifikasi kedua saat login password.</p>
                <a href="{{ route('account.totp.setup') }}" class="inline-block rounded bg-brand-700 px-4 py-1.5 text-sm text-white hover:bg-brand-800">Aktifkan TOTP</a>
            @endif
        </div>

        <div class="rounded-lg border bg-white p-6 shadow-sm">
            <h2 class="mb-1 font-semibold text-gray-700">Passkey (FIDO2/WebAuthn)</h2>
            <p class="mb-4 text-sm text-gray-500">Login tanpa password sama sekali, pakai sidik jari/Face ID/PIN perangkat atau security key.</p>

            @if ($passkeys->isEmpty())
                <p class="mb-3 text-sm text-gray-400">Belum ada passkey terdaftar.</p>
            @else
                <ul class="mb-3 divide-y text-sm">
                    @foreach ($passkeys as $passkey)
                        <li class="flex items-center justify-between py-2">
                            <span>
                                {{ $passkey->alias ?? 'Passkey' }}
                                <span class="text-xs text-gray-400">&middot; dibuat {{ $passkey->created_at->diffForHumans() }}</span>
                            </span>
                            <form method="POST" action="{{ route('account.passkeys.destroy', $passkey->id) }}" onsubmit="return confirm('Hapus passkey ini?')">
                                @csrf @method('DELETE')
                                <button class="text-xs text-red-600 hover:underline">Hapus</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif

            <button id="passkey-register" type="button" class="rounded bg-brand-700 px-4 py-1.5 text-sm text-white hover:bg-brand-800">
                + Daftarkan Passkey Baru
            </button>
            <p id="passkey-register-status" class="mt-2 text-xs text-gray-400"></p>
        </div>

        <div class="rounded-lg border bg-white p-6 shadow-sm md:col-span-2">
            <h2 class="mb-1 font-semibold text-gray-700">Biometrik Periokular (riset)</h2>
            <p class="mb-4 text-sm text-gray-500">Login dengan area sekitar mata lewat webcam biasa + PIN. Kunci privat dibuat ulang setiap login dan tidak pernah disimpan.</p>
            @if ($periocular && ! $periocular->isApproved())
                <div class="mb-3 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <strong>Menunggu persetujuan admin.</strong> Login mata baru bisa dipakai setelah disetujui.
                    @if ($periocular->hasActiveApprovalCode())
                        @if ($periocular->email_confirmed_at)
                            Admin perlu memeriksa pendaftaran ini dulu. Tunjukkan kode ini dan kartu mahasiswamu ke admin:
                        @else
                            Tunjukkan kode ini dan kartu mahasiswamu ke admin yang melihat pemindaianmu:
                        @endif
                        <span class="my-2 block text-center text-3xl font-bold tracking-[0.3em]">{{ $periocular->approval_code }}</span>
                        Kode berlaku sampai {{ $periocular->approval_code_expires_at->locale('id')->diffForHumans() }}.
                    @else
                        Kodenya sudah kedaluwarsa. Daftar ulang di depan admin.
                    @endif
                </div>
            @elseif (! $periocular && $periocularRejected)
                <p class="mb-3 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    Pendaftaran matamu ditolak atau dicabut admin. Daftar ulang di depan admin.
                </p>
            @endif
            @if ($periocular)
                <p class="mb-3 text-sm text-green-600">
                    Terdaftar &middot; {{ $periocular->conditionsDescription() }}
                    &middot; terakhir dipakai {{ $periocular->last_used_at?->diffForHumans() ?? 'belum pernah' }}
                </p>
                <div class="flex flex-wrap gap-3">
                    <a href="{{ route('periocular.templates.create') }}" class="rounded bg-brand-700 px-4 py-1.5 text-sm text-white hover:bg-brand-800">Tambah rekaman</a>
                    <a href="{{ route('periocular.register') }}" class="rounded border border-brand-700 px-4 py-1.5 text-sm text-brand-700 hover:bg-brand-50">Daftar ulang</a>
                    <form method="POST" action="{{ route('periocular.destroy') }}" onsubmit="return confirm('Hapus biometrik periokular?')">
                        @csrf @method('DELETE')
                        <button class="rounded px-4 py-1.5 text-sm text-red-600 hover:underline">Hapus</button>
                    </form>
                </div>
            @else
                <a href="{{ route('periocular.register') }}" class="inline-block rounded bg-brand-700 px-4 py-1.5 text-sm text-white hover:bg-brand-800">Daftarkan Biometrik Periokular</a>
            @endif
        </div>
    </div>

    <div class="mt-6 rounded-lg border bg-white p-6 shadow-sm">
        <h2 class="mb-1 font-semibold text-gray-700">Perangkat Lain</h2>
        <p class="mb-4 text-sm text-gray-500">
            HP hilang atau lupa keluar di komputer lain? Semua perangkat selain ini akan keluar, dan login mata di sana
            meminta password lagi. Passkey di perangkat yang hilang dihapus sendiri di kotak Passkey.
        </p>
        <form method="POST" action="{{ route('account.other-devices.destroy') }}" onsubmit="return confirm('Keluarkan semua perangkat lain?')">
            @csrf @method('DELETE')
            <button class="rounded border border-red-700 px-4 py-1.5 text-sm text-red-700 hover:bg-red-50">Keluar dari semua perangkat lain</button>
        </form>
    </div>

    <div class="mt-6 rounded-lg border bg-white p-6 shadow-sm">
        <h2 class="mb-3 font-semibold text-gray-700">Log Waktu &amp; Hasil Autentikasi</h2>
        @include('partials.auth-log-table', ['logs' => $authLogs])
    </div>

    <script src="{{ asset('js/webauthn.js') }}"></script>
    <script src="{{ asset('js/passkey-error.js') }}"></script>
    <script>
        const regBtn = document.getElementById('passkey-register');
        const regStatus = document.getElementById('passkey-register-status');

        regBtn.addEventListener('click', async () => {
            regStatus.textContent = 'Ikuti instruksi perangkat kamu...';
            const webauthn = new WebAuthn({
                registerOptions: "{{ route('webauthn.register.options') }}",
                register: "{{ route('webauthn.register') }}",
            });

            try {
                await webauthn.register();
                regStatus.textContent = 'Passkey berhasil ditambahkan, memuat ulang...';
                window.location.reload();
            } catch (e) {
                console.error(e);

                // Too long since the password was last entered; the page returns here afterwards.
                if (e instanceof Response && e.status === 423) {
                    window.location.href = "{{ route('password.confirm') }}";

                    return;
                }

                regStatus.textContent = 'Gagal mendaftarkan passkey. ' + await describePasskeyError(e);
            }
        });
    </script>
</x-layout>
