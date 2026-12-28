<x-layout title="Persetujuan Mata">
    <div class="mb-4">
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-400 hover:underline">&larr; Kembali ke Dashboard</a>
    </div>

    <h1 class="mb-2 text-lg font-semibold text-brand-700">Persetujuan Pendaftaran Mata</h1>
    <div class="mb-6 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        Mata aktif sendiri kalau emailnya dibuktikan dengan kode. Yang muncul di sini hanya yang perlu kamu periksa.
        <strong>Cocokkan wajah orangnya dengan kartu mahasiswa dan data di bawah</strong>, lalu isi kode yang muncul di layarnya.
        Kalau emailnya belum terbukti, setujui hanya kalau kamu melihat sendiri dia memindai mata.
    </div>

    @if ($errors->any())
        <div class="mb-6 rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {{ $errors->first() }}
        </div>
    @endif

    <div class="space-y-6">
        <div class="rounded-lg border bg-white p-6 shadow-sm">
            <h2 class="mb-3 font-semibold text-gray-700">Menunggu persetujuan ({{ $pending->count() }})</h2>
            @forelse ($pending as $credential)
                <div class="flex flex-wrap items-end justify-between gap-4 border-t py-4 text-sm">
                    <div>
                        <p class="font-semibold">{{ $credential->user->name }}</p>
                        <p class="text-gray-600">NIM {{ $credential->user->nim }} &middot; {{ $credential->user->kelas }} &middot; {{ $credential->user->prodi }}</p>
                        <p class="text-gray-400">{{ $credential->user->email }} &middot; dipindai {{ $credential->updated_at->locale('id')->diffForHumans() }}</p>
                        <p class="mt-1 text-gray-600">{{ $credential->email_confirmed_at ? 'Email sudah terbukti' : 'Email belum terbukti' }}</p>
                        @if ($credential->similarUser)
                            <p class="mt-2 rounded border border-red-300 bg-red-50 px-3 py-2 text-red-800">
                                <strong>Matanya mirip akun {{ $credential->similarUser->name }} (NIM {{ $credential->similarUser->nim }}).</strong>
                                Pastikan ini dua orang yang berbeda. Kalau orangnya sama, tolak.
                            </p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-end gap-2">
                        @if ($credential->user_id === auth()->id())
                            <p class="text-gray-500">Akunmu sendiri: minta admin lain.</p>
                        @elseif (! $credential->hasActiveApprovalCode())
                            <p class="text-gray-500">Kode kedaluwarsa: minta dia daftar ulang di depanmu.</p>
                        @else
                            <form method="POST" action="{{ route('admin.periocular.approve', $credential) }}" class="flex items-end gap-2">
                                @csrf
                                <div>
                                    <label class="block text-xs font-medium text-gray-500" for="code-{{ $credential->id }}">Kode di layarnya</label>
                                    <input id="code-{{ $credential->id }}" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" required
                                        class="mt-1 w-28 rounded border border-gray-300 text-center tracking-widest">
                                </div>
                                <button class="rounded bg-brand-700 px-4 py-2 text-white hover:bg-brand-800">Setujui</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('admin.periocular.destroy', $credential) }}" onsubmit="return confirm('Tolak dan hapus pendaftaran ini?')">
                            @csrf @method('DELETE')
                            <button class="rounded px-3 py-2 text-red-600 hover:underline">Tolak</button>
                        </form>
                    </div>
                </div>
            @empty
                <p class="text-sm text-gray-400">Tidak ada yang menunggu.</p>
            @endforelse
        </div>

        <div class="rounded-lg border bg-white p-6 shadow-sm">
            <h2 class="mb-3 font-semibold text-gray-700">Ditolak karena muka sudah terdaftar di akun lain</h2>
            @forelse ($duplicates as $log)
                <p class="border-t py-2 text-sm text-gray-600">
                    {{ $log->user?->name ?? 'Akun terhapus' }} (NIM {{ $log->user?->nim ?? '-' }}) &middot; {{ $log->created_at->format('d M Y H:i') }}
                    @if ($log->matchedUser)
                        <span class="block text-gray-800">Mukanya cocok dengan akun {{ $log->matchedUser->name }} (NIM {{ $log->matchedUser->nim }})</span>
                    @endif
                </p>
            @empty
                <p class="text-sm text-gray-400">Belum ada.</p>
            @endforelse
        </div>

        <div class="rounded-lg border bg-white p-6 shadow-sm">
            <h2 class="mb-3 font-semibold text-gray-700">Sudah disetujui ({{ $approved->total() }})</h2>
            @forelse ($approved as $credential)
                <div class="flex items-center justify-between gap-4 border-t py-2 text-sm">
                    <span>
                        {{ $credential->user->name }} (NIM {{ $credential->user->nim }})
                        <span class="text-gray-400">&middot; {{ match (true) { $credential->approver !== null => 'oleh '.$credential->approver->name, $credential->email_confirmed_at !== null => 'otomatis lewat kode email', default => 'oleh admin yang akunnya sudah dihapus' } }}</span>
                    </span>
                    <form method="POST" action="{{ route('admin.periocular.destroy', $credential) }}" onsubmit="return confirm('Cabut persetujuan dan hapus data matanya?')">
                        @csrf @method('DELETE')
                        <button class="text-xs text-red-600 hover:underline">Cabut</button>
                    </form>
                </div>
            @empty
                <p class="text-sm text-gray-400">Belum ada.</p>
            @endforelse
            <div class="mt-4">{{ $approved->links() }}</div>
        </div>

        <div id="link-uji" class="rounded-lg border bg-white p-6 shadow-sm">
            <h2 class="mb-1 font-semibold text-gray-700">Link uji riset</h2>
            <p class="mb-3 text-sm text-gray-600">
                Buka link ini di browser penguji. Halaman login mata lalu menanyakan siapa yang di depan kamera, dan jawabannya
                dicatat untuk paper. Berlaku {{ \App\Services\PeriocularTestSession::HOURS }} jam. Berikan hanya ke penguji yang kamu dampingi.
            </p>
            @if (session('test_link'))
                <input value="{{ session('test_link') }}" readonly onfocus="this.select()" aria-label="Link uji"
                    class="mb-3 w-full rounded border border-gray-300 bg-gray-50 text-sm text-gray-700">
            @endif
            <form method="POST" action="{{ route('admin.periocular.test-link.store') }}">
                @csrf
                <button class="rounded bg-brand-700 px-4 py-2 text-sm text-white hover:bg-brand-800">Buat link uji</button>
            </form>
        </div>
    </div>
</x-layout>
