<x-layout title="Tambah Rekaman Mata">
    <div class="mb-4">
        <a href="{{ route('account.security') }}" class="text-sm text-gray-400 hover:underline">&larr; Kembali ke Keamanan Akun</a>
    </div>

    <div id="periocular-session" class="mx-auto max-w-2xl rounded-lg border bg-white p-4 shadow-sm sm:p-6"
        data-options-url="{{ route('periocular.templates.options') }}"
        data-store-url="{{ route('periocular.templates.store') }}"
        data-done-url="{{ route('account.security') }}">
        @include('partials.research-warning')

        <h1 class="mb-1 text-lg font-semibold text-brand-700">Tambah Rekaman Mata</h1>
        <p class="mb-4 text-sm text-gray-600">
            Rekam mata lagi di hari, ruangan, atau cahaya yang <strong>berbeda</strong> dari sebelumnya. Makin beragam
            rekamannya, makin jarang login kamu ditolak.
        </p>

        @if ($remaining === 0)
            <p class="rounded border border-green-200 bg-green-50 px-4 py-2 text-sm text-green-800">
                Semua rekaman sudah lengkap. Tidak perlu menambah lagi.
            </p>
        @else
            <p class="mb-4 text-sm text-gray-600">Kamu masih bisa menambah {{ $remaining }} rekaman.</p>

            @include('periocular.partials.camera', ['mustBeWellLit' => true])

            <form id="periocular-form" class="mt-4 grid gap-4 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <label class="block text-sm font-medium" for="pin">PIN yang dipakai saat mendaftar</label>
                    <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="off" required
                        class="mt-1 w-full rounded border border-gray-300">
                </div>
                <div class="flex items-end">
                    <button id="periocular-start" class="w-full rounded bg-brand-700 py-2 font-medium text-white hover:bg-brand-800 disabled:opacity-50">
                        Mulai Merekam
                    </button>
                </div>
            </form>
        @endif
    </div>

    @if ($remaining > 0)
        @vite('resources/js/periocular/add-session.js')
    @endif
</x-layout>
