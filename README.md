# totp-vs-webauthn-poc

Proof-of-concept perbandingan dua metode login modern: **TOTP (Authenticator App)** vs **WebAuthn/Passkey (FIDO2)**, dibungkus dalam tampilan dashboard mirip **i-Gracias Telkom University** (hanya skin visual + data profil akademik untuk konteks; bukan clone fungsional sistem i-Gracias yang sebenarnya).

Setiap percobaan login (berhasil maupun gagal) dicatat ke tabel `auth_logs` (waktu, metode, status, durasi dalam ms, IP, user agent) sehingga bisa dipakai untuk analisis/skripsi perbandingan UX & kecepatan kedua metode.

## Fitur

- **Register akun** (nama, NIM, prodi, kelas, email, password)
- **Login password** biasa
- **Login password + TOTP** (two-factor, kode 6 digit dari Google Authenticator/Authy, setup via scan QR)
- **Login dengan Passkey (FIDO2/WebAuthn)** — tanpa password sama sekali, pakai biometrik/PIN perangkat atau security key
- **Dashboard akun** bergaya i-Gracias (header merah, profil NIM/prodi/kelas)
- **Logout**
- **Log waktu & hasil autentikasi** per metode, terlihat di dashboard & halaman Keamanan Akun
- Kelola TOTP (aktifkan/nonaktifkan) dan Passkey (tambah/hapus) dari halaman **Keamanan Akun**

## Stack & alasan pemilihan

| Bagian | Pilihan | Alasan |
|---|---|---|
| Backend | **Laravel 13** (PHP 8.3) | Sesuai request tim (pakai middleware Laravel), ekosistem auth paling matang di PHP |
| TOTP | `pragmarx/google2fa` + `bacon/bacon-qr-code` | Library TOTP standar RFC 6238, ringan, QR di-render sendiri jadi SVG (tanpa API eksternal) |
| WebAuthn/Passkey | `laragear/webauthn` | Implementasi FIDO2/WebAuthn server-side paling lengkap untuk Laravel, sudah sediakan trait model + request helper |
| Frontend | Blade + Tailwind CSS v4 (Vite) | Cukup untuk SSR form-based app, tidak perlu SPA untuk POC ini |
| WebAuthn client JS | `webauthn.js` bawaan paket (vanilla JS, di `public/js/`) | Tidak perlu bundel npm tambahan, cukup satu `<script>` tag |
| Database | **SQLite** (`database/database.sqlite`) | Paling gampang dijalankan semua anggota tim tanpa setup server DB; tinggal ganti `DB_CONNECTION` di `.env` kalau mau pakai MySQL (Laragon) |
| Auth logging | Tabel `auth_logs` custom + `App\Models\AuthLog::record()` | Supaya data waktu/metode/status bisa dipakai analisis kuantitatif (bahan riset), bukan cuma log teks |

## Instalasi

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm run build
php artisan serve
```

Buka `http://127.0.0.1:8000`.

Untuk development frontend dengan hot-reload, jalankan `npm run dev` di terminal terpisah (ganti `npm run build`).

## Alur yang bisa dicoba

1. **Daftar** di `/register`.
2. Login pakai **password saja** dulu di `/login`.
3. Ke **Keamanan Akun** → aktifkan **TOTP** (scan QR pakai Google Authenticator), lalu logout & login lagi — akan diminta kode TOTP setelah password.
4. Di **Keamanan Akun**, klik **+ Daftarkan Passkey Baru** (butuh browser & perangkat yang mendukung WebAuthn — Windows Hello, Touch ID, atau security key USB).
5. Logout, lalu di halaman login klik **Masuk dengan Passkey** — tanpa isi password sama sekali.
6. Lihat **Log Waktu & Hasil Autentikasi** di dashboard / halaman Keamanan Akun untuk bandingkan durasi & tingkat keberhasilan tiap metode.

## Login biometrik periokular (riset)

Metode keempat: login dengan area sekitar mata lewat **webcam RGB biasa** (tanpa inframerah) + PIN.

- Semua pemrosesan biometrik jalan **di browser** (`resources/js/periocular/`): kamera dan deteksi mata
  (MediaPipe), fitur mata, fuzzy extractor, dan kunci ECDSA P-256.
- Fitur mata: gabungan LCN 50% + CLAHE 20% + LBP 30% (blur 3x3 sebelum LBP supaya tahan noise), histogram tekstur,
  dan arah tepi, dirata-rata dengan bayangan cerminnya. Satu matriks yang dihitung dari foto LFW
  (`public/models/periocular_transform.bin`) lalu meratakan variasi dalam-orang. Kode koreksinya Hadamard +
  Reed-Solomon, 4.096 bit. Parameternya di `config.js`; mengubahnya membuat user harus daftar ulang. Perbandingan tiap komponen untuk laporan dibuat di `research/`.
- Hanya frame dengan wajah menghadap kamera (sudut kepala ±20°) dan kecerahan cukup yang dipakai; selain itu
  user diberi petunjuk di layar. Batasnya ada di `quality` pada `config.js`.
- Kacamata mengubah area mata jauh lebih besar daripada cahaya (uji nyata: bit error 4% → 19% saat kacamata
  dilepas). Dengan centang "Saya kadang memakai kacamata", mata direkam pakai dan tanpa kacamata: dua template
  (`helper_data.templates`) mengunci kunci yang sama, dan login mencoba keduanya. `auth_logs.detail` mencatat
  template yang cocok (`template:glasses` / `template:no-glasses`).
- **Akun belajar tempat baru (adaptive template)**: login yang berhasil dengan bit error ≥ 20% (tempat lain,
  arah cahaya lain) disimpan sebagai template tambahan `adapt-N` dari frame login itu, mengunci rahasia yang
  sama. Template ditandatangani kunci periokular bersama sidiknya (`/periokular/templates`), jadi hanya pemilik
  kunci yang bisa menambah. Maksimal 4 template per akun; template pendaftaran tidak pernah diganti, template
  belajar yang paling lama yang diganti (`auth_logs` metode `periocular-adapt`). Simulasi tempat yang cukup
  berbeda: 1/10 login berhasil sebelum belajar, 10/10 setelah satu login berhasil dipelajari. Tempat yang
  sangat berbeda (login pertama di sana selalu gagal) tetap perlu daftar ulang.
- **Cek wajah hidup tanpa model** (`liveness.js`): saat daftar dan login, user diminta 2 gerakan
  (satu toleh kiri/kanan dan satu gerakan acak lain: toleh, lihat atas/bawah, atau pejam) dengan batas waktu, jadi video yang
  direkam sebelumnya dan disodorkan ke kamera tidak bisa mengikuti urutannya. Saat menoleh, titik wajah
  dicek apakah bergerak seperti kepala 3D atau seperti gambar datar (foto/layar yang dimiringkan), tanpa
  kamera inframerah. Uji serangan "rekam wajah di HP lalu sodorkan" dicatat di `auth_logs` sebagai
  `liveness_failed`, diikuti penyebab, gerakan, dan angka yang terukur, misalnya
  `liveness_failed:timeout:left:0.081` (diminta toleh kiri, paling jauh 0,081; batasnya `turnThreshold`),
  `liveness_failed:wrong_movement:left>right:0.231`, `liveness_failed:not_centered:up:0.140`, atau
  `liveness_failed:flat:0.006`. Cari semuanya dengan `detail like 'liveness_failed%'`. Gerakan yang meleset diganti
  gerakan baru (3 gerakan, bukan 2), maksimal 3 percobaan per pemindaian; kalau akhirnya berhasil, penyebab percobaan sebelumnya ditulis
  setelah `redo:`, misalnya `template:default redo:timeout`.
- **Muka tidak bisa ditukar di tengah jalan**: sebelum setiap perintah kepala harus diam selama waktu acak, dan mata yang
  terlihat saat itu dibandingkan dengan mata yang direkam (`liveness_failed:face_changed`). Jadi melakukan gerakan sendiri
  lalu menyodorkan foto pemilik ditolak, dan video yang terus bergerak tidak pernah mendapat perintah.
- **Kamera virtual ditolak** (`virtual_camera`), jalur yang biasa dipakai untuk menyodorkan video atau deepfake. Dikenali
  dari namanya saja, jadi kamera virtual yang diganti namanya tetap lolos.
- **Uji pemilik asli, penyusup, dan foto/video** (`App\Services\PeriocularTestSession`): admin membuat link uji di
  `/admin/periokular` (berlaku 3 jam). Browser yang membukanya wajib memilih siapa yang di depan kamera sebelum login, dan
  pilihan itu dicatat di kolom `scenario`. Di luar link uji server mengabaikannya dan `scenario` kosong, karena server
  tidak tahu siapa yang memindai. **Untuk tabel hasil, pakai hanya baris yang `scenario`-nya terisi.** Jumlah bit salah
  dihitung browser dan tidak bisa diperiksa server (kecuali panjang kodenya), jadi uji perlu didampingi.
- **Satu muka, satu akun, di semua perangkat** (`App\Services\PeriocularMatcher`): saat mendaftar atau menambah rekaman
  (juga yang otomatis setelah login di tempat baru), browser mengirim angka ciri mata. Server mencocokkannya dengan semua akun lain di memori, lalu membuangnya.
  Kalau cocok, ditolak (`duplicate_face` di `auth_logs`) dan admin melihat akun yang bentrok. Untuk laporan: pada saat
  itu server harus dipercaya, karena angka ciri mata membuka rahasia akun sehingga pelindung yang tersisa hanya PIN.
  Mata yang mirip tapi tidak cukup untuk ditolak ditunjukkan ke admin ("Matanya mirip akun ..."): di foto LFW ini
  menemukan sekitar separuh muka kembar yang lolos pemeriksaan ketat, dengan 1 peringatan keliru per 150 pasangan.
  Rekaman pakai dan tanpa kacamata juga harus dari satu orang (`different_people`).
- Kunci privat dibuat ulang dari mata + PIN setiap login, dipakai untuk satu tanda tangan, lalu dihapus.
- Server hanya menyimpan **kunci publik** dan **helper data** (`periocular_credentials`) dan memverifikasi
  tanda tangan (`App\Services\EcdsaVerifier`). Gambar mata, PIN, dan kunci privat tidak pernah dikirim; ciri mata hanya
  dikirim saat mendaftar atau menambah rekaman (lihat atas) dan tidak disimpan.
- **Data bantu tidak diberikan ke orang yang cuma tahu email.** Data itu bisa dipakai menebak mata tanpa batas di
  luar website, jadi `/periokular/login/options` meminta kode yang dikirim ke email akun (password hanya kalau pengirim
  email belum diatur), kecuali dari perangkat tepercaya
  (`App\Services\PeriocularDevice`: cookie terenkripsi 90 hari per akun, batal kalau daftar ulang). Sesi yang sudah masuk
  pun hanya mendapatnya dari perangkat tepercaya atau dalam 15 menit setelah password atau mata dicek (30 menit setelah kode email).
- **Rekaman tambahan harus mata pemilik**: server menolak rekaman, termasuk yang otomatis, yang tidak membuka data akun itu. Kunci pendaftaran
  tidak lagi disimpan di browser.
- **Keluar dari semua perangkat lain** (`App\Services\UserSessions`): tombol di Keamanan Akun, juga otomatis saat mata
  didaftarkan ulang atau dicabut admin. Butuh `SESSION_DRIVER=database`.
- **Mata aktif setelah email dibuktikan** (`App\Services\PeriocularEmailCode`): server tidak bisa tahu mata siapa yang
  didaftarkan, jadi setiap mendaftar atau mengganti mata, pemilik akun mengetik kode 6 angka yang dikirim ke emailnya
  (berlaku 10 menit, 5 kali tebak, 10 email per hari; untuk login 20). Password yang dicuri saja tidak cukup untuk memasang mata orang lain.
  `PERIOCULAR_EMAIL_DOMAINS` membatasinya ke email kampus; kalau kosong, semua email boleh, dan itu hanya membuktikan
  emailnya bisa dibuka, bukan siapa orangnya.
- **Admin hanya memeriksa yang meragukan** (`App\Services\PeriocularApproval`, `/admin/periokular`): mata yang mirip akun lain,
  akun yang pernah ditolak (supaya tidak bisa dicoba terus di cahaya lain sampai lolos), dan yang emailnya tidak bisa
  dibuktikan. Admin diberi tahu lewat email, mencocokkan kartu mahasiswa, lalu mengisi kode 6 angka yang muncul di layar
  pendaftar (berlaku 15 menit, atau 7 hari kalau emailnya sudah terbukti). Admin tidak bisa menyetujui akunnya sendiri.
  Selama pengirim email belum diatur, semua pendaftaran lewat admin.
  Admin ditentukan lewat `ADMIN_EMAILS` (pisahkan dengan koma); **buat akunnya dulu**, baru tulis emailnya: email tidak
  diverifikasi, jadi email admin ditolak di halaman daftar. Pendaftaran dari sebelum
  aturan ini tidak pernah dibandingkan dengan akun lain, jadi persetujuannya dicabut dan pemiliknya harus daftar ulang.
- **Masuk dengan mata tidak pernah meminta password** (kecuali pengirim email belum diatur). Password hanya menjaga
  pemasangan mata (`App\Http\Middleware\ConfirmPeriocularChange`): mendaftar atau mengganti mata butuh kode email **dan**
  baru masuk dengan mata atau password (15 menit terakhir), kalau tidak passwordnya diminta lagi. Jadi laptop yang
  ditinggal terbuka bersama emailnya tidak cukup untuk memasang mata orang lain, kecuali dalam 15 menit pertama.
  Menambah rekaman cukup dengan kode email, karena rekamannya harus cocok dengan mata yang sudah terdaftar.
- **Mengubah cara login lain butuh password** (`ConfirmPasswordController`): menghapus mata, serta passkey dan TOTP,
  meminta password kalau terakhir diisi lebih dari 15 menit lalu.
- **PIN mudah ditebak ditolak** saat daftar (`pin.js`), di browser saja karena server tidak pernah menerima PIN.
- **Kunci akun** (`App\Services\LoginLockout`): 10 password salah, 5 tanda tangan salah (PIN keliru), atau 5 kode TOTP salah mengunci
  akun 15 menit dari semua alamat IP. Begitu juga 10 pemindaian mata tanpa berhasil masuk (`too_many_scans`), dihitung server
  dari challenge yang diminta. Perangkat tepercaya dihitung terpisah, jadi pemilik tetap bisa masuk saat
  orang lain memicu kunci. Uji penyusup jadi maksimal 10 kali per akun dalam 15 menit.
- **Kode authenticator tidak diminta setelah kode email**: email, mata, dan PIN sudah tiga bukti. Kalau pengirim email
  belum diatur, login mata di perangkat baru tetap memintanya bila TOTP akun itu aktif (dicatat sebagai `periocular-totp`).
- **Dua waktu di `auth_logs`**: `total_ms` dari halaman login dibuka (atau dari kegagalan sebelumnya di halaman yang sama)
  sampai hasilnya, termasuk mengetik dan menunggu email; `duration_ms` untuk login mata hanya pemindaiannya. **Untuk
  membandingkan metode, pakai `total_ms`.** Baris lama tidak punya `total_ms`.
- **Titik di atas video menunjukkan data yang diambil** (`drawFace()` di `camera.js`): titik hijau ada di tengah tiap bagian
  area mata yang polanya dihitung (`features.texture`, 8 x 4), titik biru di patokan posisi dan gerakan kepala.
- **Peringatan saat merekam** (`captureWarning()` di `quality.js`): tulisan kuning di atas video kalau cahaya kurang, silau,
  datang dari belakang atau satu sisi, wajah terlalu jauh atau dekat, tidak terlihat, atau lebih dari satu. Saat login hanya
  saran; batas yang menolak gambar ada di `PERIOCULAR_CONFIG.quality`. **Saat mendaftar dan menambah rekaman, cahayanya harus
  bagus dulu**, karena semua login berikutnya dan pencarian muka ganda bergantung pada rekaman itu. Ini diperiksa di
  browser, jadi tidak menahan orang yang mengubah kode halamannya.
- Halaman: `/periokular/daftar` (setelah login) dan `/periokular/masuk`. Semua percobaan tercatat di `auth_logs`
  dengan metode `periocular`, termasuk alasan gagal (`not_recognized`, `liveness_failed`, `poor_capture`,
  `bad_signature`, ...). Pendaftaran yang gagal di depan kamera dicatat dengan metode `periocular-register`.
- Eksperimen dan uji kelayakan: lihat `research/README.md`.

Setelah `git pull`: `npm install` (sekaligus menyalin runtime MediaPipe/ONNX ke `public/vendor/`),
`npm run build`, `php artisan migrate`. Test: `php artisan test` dan `npm run test:periocular`.

Keterbatasan riset yang perlu ditulis di laporan: fitur tanpa model (LCN, CLAHE, LBP) membedakan orang kurang
baik dibanding model CNN dan belum tahan terhadap kepala yang menoleh jauh; **bingkai kacamata yang mirip bisa
membuat orang lain lolos** (data sintetis dengan bingkai identik: FAR 39%, karena bit paling stabil berasal dari
bingkai, bukan mata), sehingga perlu diukur dengan data asli dan bisa diperbaiki dengan memusatkan fitur pada
rata-rata populasi (termasuk pemakai kacamata); beberapa template untuk satu kunci (kacamata, tempat yang
dipelajari) membocorkan di mana bit antar-kondisi berbeda (bukan rahasianya), makin banyak template makin banyak
kebocoran; tantangan gerakan acak masih bisa ditembus video yang dikendalikan langsung (deepfake real-time, virtual webcam)
dan cek 3D hanya menangkap gambar datar, bukan video wajah asli yang menoleh; penghapusan kunci di JavaScript bersifat
*best effort*; format tanda tangan belum dibungkus sebagai assertion WebAuthn standar.

## Pengaturan untuk hosting

- Database: SQLite hilang di hosting yang berkasnya tidak permanen; pakai MySQL atau PostgreSQL (`DB_CONNECTION`).
  Semua test PHP lolos di SQLite, MySQL 8.4, dan PostgreSQL (PGlite).
- `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://domain`, `WEBAUTHN_ID=domain`, dan
  `TRUSTED_PROXIES=*` kalau aplikasi hanya bisa dicapai lewat proxy hosting. `APP_KEY` jangan diganti setelah
  dipakai: rahasia TOTP dan cookie perangkat tepercaya dienkripsi dengannya.
- Build: `composer install --no-dev`, `npm ci`, `npm run build`. Deploy: `php artisan migrate --force`.

### Gratis tanpa server sendiri: Vercel + Neon

`Dockerfile` dan `vercel.json` sudah mengisi semua pengaturan di atas. Yang wajib diisi hanya `APP_KEY` dan `DB_URL`.

1. Buat database di [Neon](https://neon.com) (region Singapore), lalu salin *connection string*-nya. Matikan
   *connection pooling* supaya alamatnya tidak memuat `-pooler`.
2. Di [Vercel](https://vercel.com/new): impor repo ini dan isi *Environment Variables*: `DB_URL` dengan alamat tadi dan
   `APP_KEY` dengan hasil `php artisan key:generate --show`.
3. Supaya kode email terkirim, isi `MAIL_USERNAME` (alamat Gmail pengirim) dan `MAIL_PASSWORD`
   ([sandi aplikasi](https://support.google.com/accounts/answer/185833) tanpa spasi, bukan password Gmail). Penyedia lain:
   ganti juga `MAIL_HOST` dan `MAIL_PORT`.
4. Kalau berkas deploy belum ada di `main`, ganti *Production Branch* di pengaturan proyek, lalu deploy ulang.
   Migrasi dijalankan otomatis setiap kali server menyala.

Passkey dan data mata di perangkat terikat ke domain produksi, jadi jangan menggantinya setelah peserta mendaftar.
Server tidur setelah 5 menit sepi; buka situsnya dulu sebelum sesi uji supaya waktu menyala tidak ikut terukur.
Hasil `auth_logs` bisa diambil dari SQL Editor Neon. Image yang sama jalan di Railway, dan di Render lewat `render.yaml`.

## Catatan & keterbatasan

- WebAuthn butuh konteks aman: `localhost` otomatis dianggap *secure context* oleh browser, tapi untuk deploy ke domain lain wajib HTTPS. Set `WEBAUTHN_ID` di `.env` ke domain produksi kalau sudah deploy.
- Pendaftaran passkey (`webauthn/register/options`, `webauthn/register`) sengaja diletakkan di belakang middleware `auth` — hanya user yang sudah login (lewat password/TOTP) yang boleh menambahkan passkey baru. Login passkey sendiri (`webauthn/login*`) terbuka untuk guest, sesuai sifatnya yang *passwordless*.
- Kolom sensitif (`totp_secret`, `password`) disembunyikan dari serialisasi model (`#[Hidden(...)]` di `App\Models\User`).
- Ini POC riset, bukan untuk produksi langsung — belum ada verifikasi email atau recovery codes untuk TOTP.
