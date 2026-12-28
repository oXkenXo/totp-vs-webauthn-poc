<x-layout title="Kode Email">
    <div class="mx-auto max-w-sm rounded-lg border bg-white p-6 shadow-sm">
        <p class="mb-1 text-xs font-medium text-gray-500">Langkah 1 dari 2</p>
        <h1 class="mb-1 text-lg font-semibold text-brand-700">Buktikan emailmu</h1>
        <p class="mb-6 text-sm text-gray-600">
            Kami kirim kode 6 angka ke <strong class="break-words">{{ auth()->user()->email }}</strong>. Ini memastikan hanya pemilik akun
            yang bisa {{ $isExtraRecording ? 'menambah rekaman' : 'mendaftarkan' }} mata. Setelah itu tinggal pindai mata, tanpa password.
        </p>

        @if ($errors->any())
            <div class="mb-4 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                {{ $errors->first() }}
            </div>
        @endif

        @if ($isPending)
            <form method="POST" action="{{ route('periocular.email-code.update') }}" class="space-y-4">
                @csrf @method('PUT')
                <input type="hidden" name="extra_recording" value="{{ (int) $isExtraRecording }}">
                <div>
                    <label class="block text-sm font-medium" for="code">Kode dari email</label>
                    <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" autofocus required
                        class="mt-1 w-full rounded border border-gray-300 text-center text-2xl tracking-[0.3em]">
                </div>
                <button class="w-full rounded bg-brand-700 py-2 font-medium text-white hover:bg-brand-800">Lanjutkan</button>
            </form>
        @endif

        <form method="POST" action="{{ route('periocular.email-code.store') }}" @class(['mt-3' => $isPending])>
            @csrf
            <input type="hidden" name="extra_recording" value="{{ (int) $isExtraRecording }}">
            <button @class([
                'w-full rounded py-2',
                'text-sm text-brand-700 hover:underline' => $isPending,
                'bg-brand-700 font-medium text-white hover:bg-brand-800' => ! $isPending,
            ])>{{ $isPending ? 'Kirim ulang kode' : 'Kirim kode' }}</button>
        </form>

        <p class="mt-4 border-t pt-4 text-center text-sm text-gray-500">
            Tidak bisa membuka email ini?
            <a href="{{ route($isExtraRecording ? 'periocular.templates.create' : 'periocular.register', ['tanpa_email' => 1]) }}" class="text-brand-700 hover:underline">
                {{ $isExtraRecording ? 'Pakai password' : 'Daftar di depan admin' }}
            </a>
        </p>
    </div>
</x-layout>
