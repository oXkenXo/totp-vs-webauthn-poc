Kode untuk {{ $isLogin ? 'masuk dengan mata di perangkat baru' : 'mendaftarkan mata' }}:

{{ $code }}

Kode ini berlaku {{ $minutes }} menit. Ketik di halaman yang sedang kamu buka.

@if ($isLogin)
Jangan berikan kode ini ke siapa pun, termasuk ke admin. Kalau kamu tidak sedang masuk, abaikan email ini: orang lain mungkin mengetik alamat emailmu.
@else
Jangan berikan kode ini ke siapa pun, termasuk ke admin. Kalau kamu tidak sedang mendaftarkan mata, berarti orang lain tahu password akunmu: segera beri tahu admin.
@endif

PerioStecu, prototipe riset SecuLab (bukan iGracias resmi)
