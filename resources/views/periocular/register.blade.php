<x-layout title="Daftarkan Biometrik Periokular">
    <div class="mb-4">
        <a href="{{ route('account.security') }}" class="text-sm text-gray-400 hover:underline">&larr; Kembali ke Keamanan Akun</a>
    </div>

    <div id="periocular-register" class="mx-auto max-w-2xl rounded-lg border bg-white p-4 shadow-sm sm:p-6"
        data-options-url="{{ route('periocular.register.options') }}"
        data-store-url="{{ route('periocular.register.store') }}"
        data-failure-url="{{ route('periocular.register.failure') }}"
        data-done-url="{{ route('account.security') }}">
        @include('partials.research-warning')

        <h1 class="mb-1 text-lg font-semibold text-brand-700">Daftarkan Biometrik Periokular</h1>
        <p class="mb-4 text-sm text-gray-600">
            Kamera membaca area sekitar mata. Gambar mata, PIN, dan kunci privat tidak pernah dikirim ke server.
            <strong>Satu muka hanya untuk satu akun:</strong> saat mendaftar atau menambah rekaman (kadang otomatis setelah login di tempat baru),
            angka ciri matamu dikirim untuk dicocokkan dengan akun lain, lalu dibuang dan tidak disimpan.
        </p>

        <p class="mb-4 rounded border border-gray-200 bg-gray-50 px-4 py-2 text-sm text-gray-700">
            @if ($isActiveAtOnce)
                Emailmu sudah terbukti. Setelah pemindaian berhasil, login mata <strong>langsung aktif</strong>.
            @elseif ($isEmailConfirmed)
                Emailmu sudah terbukti, tapi pendaftaran akun ini <strong>perlu diperiksa admin</strong>. Setelah pemindaian muncul kode
                untuk ditunjukkan ke admin.
            @else
                Daftarlah <strong>di depan admin</strong> dan bawa kartu mahasiswa. Setelah pemindaian muncul kode untuk admin;
                login mata aktif setelah disetujui.
            @endif
        </p>

        @if ($credential)
            <p class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800">
                Kamu sudah terdaftar ({{ $credential->conditionsDescription() }}). Mendaftar lagi akan menggantikan data lama.
            </p>
        @endif

        @include('periocular.partials.camera', ['mustBeWellLit' => true])

        <form id="periocular-form" class="mt-4 grid gap-4 sm:grid-cols-3">
            <div>
                <label class="block text-sm font-medium" for="pin">PIN (6–12 digit)</label>
                <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="new-password" required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <div>
                <label class="block text-sm font-medium" for="pin_confirmation">Ulangi PIN</label>
                <input id="pin_confirmation" name="pin_confirmation" type="password" inputmode="numeric" autocomplete="new-password" required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <div class="flex items-end">
                <button id="periocular-start" class="w-full rounded bg-brand-700 py-2 font-medium text-white hover:bg-brand-800 disabled:opacity-50">
                    Mulai Pendaftaran
                </button>
            </div>
            <label class="flex items-start gap-2 text-sm text-gray-600 sm:col-span-3">
                <input id="glasses" name="glasses" type="checkbox" class="mt-0.5 rounded border-gray-300">
                <span>
                    Saya kadang memakai kacamata. Mata direkam dua kali: <strong>pakai kacamata</strong> dulu, lalu
                    <strong>tanpa kacamata</strong>, supaya login bisa dengan atau tanpa kacamata.
                </span>
            </label>
            <label class="flex items-start gap-2 text-sm text-gray-600 sm:col-span-3">
                <input id="remember" name="remember" type="checkbox" class="mt-0.5 rounded border-gray-300">
                <span>
                    Percayai perangkat ini: login cukup mata dan PIN selama {{ \App\Services\PeriocularDevice::TRUST_DAYS }} hari.
                    <strong>Centang hanya di perangkat milikmu sendiri. Tanpa centang, {{ \App\Services\PeriocularEmailCode::canSendEmail() ? 'kode email' : 'password' }} diminta setiap login mata.</strong>
                </span>
            </label>
        </form>
    </div>

    @vite('resources/js/periocular/register.js')
</x-layout>
