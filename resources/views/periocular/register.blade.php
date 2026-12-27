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

        <h1 class="mb-1 text-lg font-semibold text-red-700">Daftarkan Biometrik Periokular</h1>
        <p class="mb-4 text-sm text-gray-600">
            Kamera membaca area sekitar mata. Semua pemrosesan terjadi di perangkat ini: server hanya menerima kunci publik
            dan data bantu, tidak pernah gambar mata, PIN, atau kunci privat.
        </p>

        @if ($credential)
            <p class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800">
                Kamu sudah terdaftar ({{ $credential->conditionsDescription() }}). Mendaftar lagi akan menggantikan data lama.
            </p>
        @endif

        @include('periocular.partials.camera')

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
                <button id="periocular-start" class="w-full rounded bg-red-700 py-2 font-medium text-white hover:bg-red-800 disabled:opacity-50">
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
                <input id="remember" name="remember" type="checkbox" checked class="mt-0.5 rounded border-gray-300">
                <span>
                    Percayai perangkat ini: login mata tanpa password selama {{ \App\Services\PeriocularDevice::TRUST_DAYS }} hari, dan bisa menambah
                    rekaman selama 14 hari (kunci pendaftaran disimpan terenkripsi di browser ini, tanpa PIN). <strong>Hilangkan centang di perangkat bersama.</strong>
                </span>
            </label>
        </form>
    </div>

    @vite('resources/js/periocular/register.js')
</x-layout>
