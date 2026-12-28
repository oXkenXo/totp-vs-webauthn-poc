<x-layout title="Masuk dengan Periokular">
    <div id="periocular-login" class="mx-auto max-w-2xl rounded-lg border bg-white p-4 shadow-sm sm:p-6"
        data-options-url="{{ route('periocular.login.options') }}"
        data-verify-url="{{ route('periocular.login.verify') }}"
        data-adapt-options-url="{{ route('periocular.templates.options') }}"
        data-adapt-store-url="{{ route('periocular.templates.store') }}">
        @include('partials.research-warning')

        <h1 class="mb-1 text-lg font-semibold text-brand-700">Masuk dengan Biometrik Periokular</h1>
        <p class="mb-4 text-sm text-gray-600">
            Isi email dan PIN, lalu tatap kamera. Ikuti 2 gerakan singkat di atas kamera, lalu tatap lurus untuk verifikasi.
        </p>

        @include('periocular.partials.camera')

        <p id="periocular-other-ways" class="mt-3 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" hidden>
            Masih belum berhasil?
            <a href="{{ route('login') }}" class="font-semibold underline">Masuk dengan password atau passkey</a> dulu.
        </p>

        <form id="periocular-form" class="mt-4 grid gap-4 sm:grid-cols-3">
            <div>
                <label class="block text-sm font-medium" for="email">Email</label>
                <input id="email" name="email" type="email" value="{{ $email }}" autocomplete="username" required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <div>
                <label class="block text-sm font-medium" for="pin">PIN</label>
                <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="off" required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <div class="flex items-end">
                <button id="periocular-start" class="w-full rounded bg-brand-700 py-2 font-medium text-white hover:bg-brand-800 disabled:opacity-50">
                    Masuk
                </button>
            </div>
            <div id="periocular-proof" class="space-y-2 sm:col-span-3" hidden>
                @if ($usesEmailCode)
                    <label class="block text-sm font-medium" for="code">Kode dari email</label>
                    <p class="text-xs text-gray-500">Hanya diminta di perangkat yang belum kamu percayai. Kalau tidak ada di kotak masuk, cek folder spam.</p>
                    <div class="flex items-center gap-3">
                        <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"
                            class="w-40 rounded border border-gray-300 text-center text-lg tracking-[0.2em]">
                        <button id="periocular-resend" type="button" class="text-sm text-brand-700 hover:underline disabled:opacity-50">Kirim ulang kode</button>
                    </div>
                @else
                    <label class="block text-sm font-medium" for="password">Password akun</label>
                    <p class="text-xs text-gray-500">Hanya diminta di perangkat yang belum kamu percayai, supaya orang yang cuma tahu emailmu tidak bisa mencoba-coba.</p>
                    <input id="password" name="password" type="password" autocomplete="current-password"
                        class="w-full rounded border border-gray-300">
                @endif
                <label class="flex items-start gap-2 text-sm text-gray-600">
                    <input id="trust_device" name="trust_device" type="checkbox" class="mt-0.5 rounded border-gray-300">
                    <span>
                        Percayai perangkat ini selama {{ \App\Services\PeriocularDevice::TRUST_DAYS }} hari: login berikutnya cukup mata dan PIN.
                        <strong>Jangan dicentang di perangkat bersama.</strong>
                    </span>
                </label>
            </div>
            @if ($askScenario)
            <div class="sm:col-span-3">
                <label class="block text-sm font-medium" for="scenario">Mode uji: siapa yang di depan kamera?</label>
                <select id="scenario" name="scenario" required class="mt-1 w-full rounded border border-gray-300 text-sm text-gray-700">
                    <option value="" selected>Pilih dulu</option>
                    <option value="genuine">Pemilik asli (wajah sendiri)</option>
                    <option value="impostor">Uji penyusup (wajah orang lain)</option>
                    <option value="spoof">Uji spoofing (foto/video di layar)</option>
                </select>
            </div>
            @endif
        </form>

        <p class="mt-4 text-center text-sm text-gray-600">
            <a href="{{ route('login') }}" class="text-brand-700 hover:underline">Kembali ke metode login lain</a>
        </p>
    </div>

    @vite('resources/js/periocular/login.js')
</x-layout>
