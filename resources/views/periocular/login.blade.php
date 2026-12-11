<x-layout title="Masuk dengan Periokular">
    <div id="periocular-login" class="mx-auto max-w-2xl rounded-lg border bg-white p-4 shadow-sm sm:p-6"
        data-options-url="{{ route('periocular.login.options') }}"
        data-verify-url="{{ route('periocular.login.verify') }}"
        data-adapt-options-url="{{ route('periocular.templates.options') }}"
        data-adapt-store-url="{{ route('periocular.templates.store') }}">
        @include('partials.research-warning')

        <h1 class="mb-1 text-lg font-semibold text-red-700">Masuk dengan Biometrik Periokular</h1>
        <p class="mb-4 text-sm text-gray-600">
            Isi email dan PIN, lalu tatap kamera. Ikuti 2 gerakan singkat di atas kamera, lalu tatap lurus untuk verifikasi.
        </p>

        @include('periocular.partials.camera')

        <form id="periocular-form" class="mt-4 grid gap-4 sm:grid-cols-3">
            <div>
                <label class="block text-sm font-medium" for="email">Email</label>
                <input id="email" name="email" type="email" autocomplete="username" required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <div>
                <label class="block text-sm font-medium" for="pin">PIN</label>
                <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="current-password" required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <div class="flex items-end">
                <button id="periocular-start" class="w-full rounded bg-red-700 py-2 font-medium text-white hover:bg-red-800 disabled:opacity-50">
                    Masuk
                </button>
            </div>
            <div class="sm:col-span-3">
                <label class="block text-xs font-medium text-gray-500" for="scenario">Skenario uji riset (biarkan default jika login biasa)</label>
                <select id="scenario" name="scenario" class="mt-1 w-full rounded border border-gray-300 text-sm text-gray-700">
                    <option value="genuine" selected>Pemilik asli (wajah sendiri)</option>
                    <option value="impostor">Uji penyusup (wajah orang lain)</option>
                    <option value="spoof">Uji spoofing (foto/video di layar)</option>
                </select>
            </div>
        </form>

        <p class="mt-4 text-center text-sm text-gray-600">
            <a href="{{ route('login') }}" class="text-red-700 hover:underline">Kembali ke metode login lain</a>
        </p>
    </div>

    @vite('resources/js/periocular/login.js')
</x-layout>
