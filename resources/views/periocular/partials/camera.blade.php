{{-- Large, high-contrast instruction banner placed ABOVE the camera so users don't look down while scanning. --}}
<div id="periocular-status"
    class="mb-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-center text-base font-semibold text-gray-800 transition-colors sm:text-lg"
    role="status" aria-live="polite">
    Siap memindai. Isi form di bawah lalu tekan tombol untuk memulai.
</div>

{{-- Mirrored preview so moving left feels natural; tall 3:4 frame on mobile (Face ID style), 16:9 on desktop. --}}
<div class="relative aspect-[3/4] w-full overflow-hidden rounded-lg bg-gray-900 sm:aspect-video">
    <div class="absolute inset-0 -scale-x-100">
        <video id="periocular-video" class="h-full w-full object-cover" playsinline muted></video>
        <canvas id="periocular-overlay" class="pointer-events-none absolute inset-0 h-full w-full object-cover"></canvas>
    </div>
    {{-- Light and distance advice, visible during every phase of the scan while the banner gives the instructions. --}}
    <p id="periocular-warning" role="status" hidden
        class="absolute inset-x-2 bottom-2 rounded-md bg-amber-300 px-3 py-2 text-center text-sm font-semibold text-amber-950 shadow sm:text-base"></p>
</div>
{{-- Must describe what drawFace() in camera.js draws. --}}
<ul class="mt-3 space-y-1 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs leading-relaxed text-gray-700">
    <li class="flex gap-2">
        <span class="mt-1 size-2.5 shrink-0 rounded-full bg-green-400 ring-1 ring-black/50" aria-hidden="true"></span>
        <span><strong>Titik hijau: data yang diambil.</strong> Pola kulit, alis, dan kelopak di sekitar tiap titik diubah menjadi angka.</span>
    </li>
    <li class="flex gap-2">
        <span class="mt-1 size-2.5 shrink-0 rounded-full bg-blue-400 ring-1 ring-black/50" aria-hidden="true"></span>
        <span><strong>Titik biru: patokan gerakan.</strong> Hanya untuk memeriksa posisi dan gerakan kepala, bukan untuk mengenali kamu.</span>
    </li>
    <li>Gambar dari kamera tidak pernah dikirim ke server.</li>
</ul>
<p class="mt-2 text-xs leading-relaxed text-gray-600">
    Masukkan wajah ke dalam oval: <span class="font-medium text-green-700">hijau</span> = posisi pas &amp; merekam,
    <span class="font-medium text-red-700">merah</span> = ikuti petunjuk di atas kamera.
    Tulisan <span class="font-medium text-amber-800">kuning</span> muncul kalau cahaya atau jarakmu perlu diperbaiki.
    @if ($mustBeWellLit ?? false)
        <strong>Perekaman baru mulai setelah cahayanya bagus</strong>, supaya login berikutnya lebih mudah dikenali.
    @endif
    Gunakan cahaya dari depan wajah dan lepas kacamata gelap.
</p>
