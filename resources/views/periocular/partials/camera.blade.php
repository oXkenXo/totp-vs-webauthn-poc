{{-- Mirrored preview so moving left feels natural; the crop itself is taken from the unmirrored frame. --}}
<div class="relative aspect-video w-full overflow-hidden rounded bg-gray-900">
    <div class="absolute inset-0 -scale-x-100">
        <video id="periocular-video" class="h-full w-full object-cover" playsinline muted></video>
        <canvas id="periocular-overlay" class="pointer-events-none absolute inset-0 h-full w-full object-cover"></canvas>
    </div>
</div>
<p class="mt-2 text-xs text-gray-400">
    Masukkan wajah ke dalam oval: <span class="text-green-600">hijau</span> = posisi pas dan sedang merekam,
    <span class="text-red-600">merah</span> = ikuti petunjuk di bawah video. Kotak hijau kecil = area mata yang dibaca.
    Gunakan cahaya dari depan wajah dan lepas kacamata gelap.
</p>
