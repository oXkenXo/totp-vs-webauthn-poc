# Riset periokular (Python, offline)

Folder ini untuk eksperimen, bukan bagian dari proses login. Website tidak pernah memanggil
Python: semua pemrosesan login terjadi di browser (`resources/js/periocular/`).

## Setup (sekali)

```bash
conda create -n periokular python=3.11 -y
conda activate periokular
pip install -r requirements.txt
```

Model deteksi wajah MediaPipe dipakai bersama dengan website. Kalau `npm install` belum
berhasil mengunduhnya, unduh manual `face_landmarker.task` dari
https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task
ke `public/models/`.

## Alur

1. **Rekam data** (dengan persetujuan tertulis subjek), 2–3 sesi per orang di waktu atau cahaya berbeda:

   ```bash
   python record.py --subject s01 --session 1
   python record.py --subject s01 --session 2
   ```

   Hasil: `research/data/s01/session1/*.png`. Folder `data/` tidak ikut ke git. Seperti website, hanya frame
   yang menghadap kamera (±20°) dan cukup terang yang disimpan. Untuk eksperimen pengaruh sudut kepala, rekam
   sesi terpisah dengan `--no-quality-gate` sambil menoleh pada sudut tertentu (sudutnya tampil di preview).

   **Eksperimen kacamata**: untuk pemakai kacamata, rekam minimal 2 sesi per kondisi:

   ```bash
   python record.py --subject s01 --session 1 --condition glasses
   python record.py --subject s01 --session 2 --condition glasses
   python record.py --subject s01 --session 1 --condition no-glasses
   python record.py --subject s01 --session 2 --condition no-glasses
   ```

   `evaluate.py` lalu membandingkan **1 template** (daftar pakai kacamata saja) dengan **template per kondisi**
   (seperti centang "Saya kadang memakai kacamata" di website): FRR per kondisi login dan FAR keduanya
   (`results/conditions_<metode>.csv`). Usahakan beberapa subjek memakai **bingkai yang mirip**: di data
   sintetis dengan bingkai identik, FAR naik ke 39%, karena bit paling stabil justru berasal dari bingkai,
   bukan dari mata. Ini perlu diukur dengan data asli dan dilaporkan.

2. **Uji kelayakan dan perbandingan metode** (tanpa training):

   ```bash
   python evaluate.py --features all         # lcn-grid, clahe-grid, lbp-hist, pixel-grid + tabel perbandingan
   python evaluate.py --features lbp-hist    # satu metode saja
   ```

   Tabel perbandingannya juga disimpan ke `results/comparison.csv`, siap dipakai di laporan.
   Setiap metode juga punya laporan **per akun** (`results/per_account_<metode>.csv`): FRR, rata-rata dan
   bit error terburuk, serta berapa kali orang lain berhasil membuka akun itu. Akurasi memang berbeda antar
   orang (kacamata, bulu mata, tekstur kulit, seberapa diam kepalanya), jadi angka ini perlu dilaporkan juga.
   Hasil soft decoding (yang dipakai website) dan majority voting biasa ditampilkan berdampingan.

   Lihat dua angka utama:
   - **EER** kemiripan: makin kecil makin baik.
   - **FRR dan FAR pemulihan kunci** untuk tiap panjang kode pengulangan. FRR = user asli gagal
     login, FAR = orang lain berhasil membuka kunci. FAR harus 0%.

3. **Coba model pretrained** (tanpa training):

   ```bash
   python export_onnx.py
   python evaluate.py --features onnx
   ```

   Ini hanya untuk pembanding di laporan: website selalu memakai gabungan LCN + CLAHE + LBP.
   Kalau model CNN terbukti lebih baik, ia bisa ditambahkan sebagai bagian keempat gabungan itu.

4. **Transformasi website**: website memakai fitur yang lebih kaya, satu matriks perataan, dan kode
   Hadamard + Reed-Solomon. Matriksnya dihitung dari foto LFW (butuh `crops.npz` dan `crops_latar.npz`
   dari `eval_dataset.py` dan `eval_features.py --build-background`):

   ```bash
   python -I website_transform.py --export     # menulis public/models/periocular_transform.bin
   python -I website_transform.py --parity 0   # lalu 1: data uji per separuh orang
   node eval_website.mjs 0                     # lalu 1: kode website yang asli dijalankan di LFW
   python -I eval_sessions.py 0                # lalu 1 dan sum: cara menggabungkan beberapa sesi pendaftaran
   node eval_website.mjs 0 4                   # lalu 1: 4 sesi digabung, dengan kode website yang asli
   ```

   `--export` mencetak hash yang harus disalin ke `transform.sha256` di `config.js`. Setelah itu semua
   akun harus mendaftar ulang. `evaluate.py` masih memakai kode pengulangan versi lama, sebagai pembanding.

## Harus tetap sama dengan website

| Hal | Python | Website |
|---|---|---|
| Geometri potongan mata | `periocular_crop.py` (`CROP_*`) | `config.js` (`crop`) dan `camera.js` |
| Ukuran grid fitur | `evaluate.py` (`GRID_*`) | `config.js` (`features.grid`) |
| Bobot gabungan | `evaluate.py` (`FUSION_WEIGHTS`, `fusion_extractor`) | `config.js` (`features.fusion`), `features.js` |
| Normalisasi kontras lokal | `evaluate.py` (`LCN_*`, `local_contrast_normalize`) | `config.js` (`features.lcn`), `features.js` |
| CLAHE dan LBP | `evaluate.py` (`CLAHE_*`, `LBP_*`, `clahe`, `lbp_histogram`) | `config.js` (`features.clahe`, `features.lbp`), `descriptors.js` |
| Batas sudut kepala dan kecerahan | `periocular_crop.py` (`QUALITY_*`, `head_pose`) | `config.js` (`quality`), `camera.js` |
| Histogram tekstur dan arah tepi | `website_transform.py` (`texture_histogram`, `edge_histogram`) | `config.js` (`features.texture`, `features.edges`), `descriptors.js` |
| Matriks perataan | `website_transform.py` (`fit`, `pack`) | `config.js` (`transform`), `transform.js` |
| Skema fuzzy extractor | `website_transform.py` (`attempts`, `website_planes`) | `fuzzy-extractor.js`, `error-correction.js` |
