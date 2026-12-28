<x-layout title="Konfirmasi Password">
    <div class="mx-auto max-w-sm rounded-lg border bg-white p-6 shadow-sm">
        <h1 class="mb-1 text-lg font-semibold text-brand-700">Konfirmasi Password</h1>
        <p class="mb-6 text-sm text-gray-500">
            Isi password akun <strong>{{ auth()->user()->email }}</strong> sebelum mengubah cara login. Ini mencegah orang lain
            mendaftarkan mata atau passkey miliknya di akunmu. Masuk dengan mata tetap tanpa password.
        </p>

        @if ($errors->any())
            <div class="mb-4 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-4">
            @csrf
            <div>
                <label class="block text-sm font-medium" for="password">Password akun</label>
                <input id="password" name="password" type="password" autocomplete="current-password" autofocus required
                    class="mt-1 w-full rounded border border-gray-300">
            </div>
            <button class="w-full rounded bg-brand-700 py-2 font-medium text-white hover:bg-brand-800">Lanjutkan</button>
        </form>

        <p class="mt-4 text-center text-sm">
            <a href="{{ route('dashboard') }}" class="text-gray-400 hover:underline">Batal, kembali ke dashboard</a>
        </p>
    </div>
</x-layout>
