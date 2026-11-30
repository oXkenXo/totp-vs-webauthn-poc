"""Try fixes for the problems eval_dataset.py found on LFW, without touching the website.

eval_dataset.py showed two problems with the website's pipeline on LFW still photos:
1. Bits of different people agree far more than 50% (a shared "average eye" component), so the
   most stable bits chosen at enrollment are shared by everyone and impostors unlock accounts.
2. The repetition code only corrects up to ~12-15% bit errors.

This script tests, with the same crops and the same identity split as eval_dataset.py:

Feature transforms (fitted on other people only, see "folds" below):
  none        the website as it is
  center      subtract the population-mean feature (then bit selection = stable AND distinctive)
  white-K     center + PCA whitening to K dimensions: directions that vary a lot for everyone
              (light, general eye shape) are shrunk, subtle directions are amplified
Error-correcting codes on top of SimHash (128-bit secret, soft decoding as on the website):
  rep5-2048   the website: repetition 5, 640 most stable of 2048 projections
  rep16-4096  control: repetition 16, 2048 most stable of 4096 projections (same bit budget as below)
  had-rs      Hadamard [64, 7] blocks (soft decoded with a fast Hadamard transform) + Reed-Solomon
              (32, 19) over 7-bit symbols: 133-bit secret, 2048 most stable of 4096 projections.
              The Reed-Solomon decoder is simulated exactly as bounded-distance decoding: the key
              opens when at most 6 of the 32 Hadamard blocks are decoded wrongly (Hao, Anderson and
              Daugman used this construction for iris codes, 2006).

Folds: identities are split in two halves. Each half is evaluated (enrollment, genuine and impostor
attempts all from that half) with statistics (mean, PCA) fitted on every usable crop outside it,
so nothing is fitted on the people being tested. The "none" transform uses the same folds, so
all rows have the same attempts and can be compared directly.

Usage (from the repository root, after eval_dataset.py has created the crop cache):
    research/.venv/Scripts/python -I research/eval_improvements.py --copy-to D:/projects/laporan-lfw
"""

from __future__ import annotations

import argparse
import shutil
import sys
import time
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))  # python -I does not add the script folder; the research folder is trusted.

import eval_dataset as ed  # noqa: E402
import evaluate as ev  # noqa: E402

SECRET_BITS = ev.SECRET_BITS
HADAMARD_ORDER = 6  # first-order Reed-Muller RM(1, 6): 64-bit blocks carrying 7 bits
HADAMARD_LENGTH = 2**HADAMARD_ORDER
RS_LENGTH, RS_DATA = 32, 19  # 32 blocks, 19 * 7 = 133 secret bits, corrects 6 wrong blocks
RS_CORRECTABLE = (RS_LENGTH - RS_DATA) // 2
PLANE_SEED = 20261119  # same seed as evaluate.FuzzyExtractor

CODES = {
    "rep5-2048": {"kind": "repetition", "repetition": 5, "projections": 2048},
    "rep16-4096": {"kind": "repetition", "repetition": 16, "projections": 4096},
    "had-rs": {"kind": "hadamard", "projections": 4096, "order": HADAMARD_ORDER, "blocks": RS_LENGTH, "data": RS_DATA},
}


def nice(key: str) -> str:
    """Readable Indonesian name, without abbreviations, for plots and the report."""
    names = {
        "none": "tanpa perubahan",
        "center": "pemusatan",
        "rep5-2048": "pengulangan 5x (website)",
        "rep16-4096": "pengulangan 16x",
        "had-rs": "Hadamard + Reed-Solomon",
        ed.WEBSITE_LABEL: "website (kontras lokal 0,5 / pemerataan kontras 0,2 / tekstur 0,3)",
        "lcn+lbp 0.5/0/0.5": "kontras lokal 0,5 + tekstur 0,5",
    }
    if key.startswith("white-"):
        return f"perataan {key.split('-')[1]} arah"
    return names.get(key, key)


def hadamard_matrix(order: int) -> np.ndarray:
    h = np.array([[1.0]])
    for _ in range(order):
        h = np.block([[h, h], [h, -h]])
    return h


HADAMARD = hadamard_matrix(HADAMARD_ORDER)
_HADAMARD_BY_ORDER = {HADAMARD_ORDER: HADAMARD}


def hadamard_for(code: dict) -> np.ndarray:
    order = code.get("order", HADAMARD_ORDER)
    if order not in _HADAMARD_BY_ORDER:
        _HADAMARD_BY_ORDER[order] = hadamard_matrix(order)
    return _HADAMARD_BY_ORDER[order]


def blocks_of(code: dict) -> int:
    return code.get("blocks", RS_LENGTH)


def correctable_blocks(code: dict) -> int:
    """Wrong Hadamard blocks a Reed-Solomon (blocks, data) code corrects."""
    return (blocks_of(code) - code.get("data", RS_DATA)) // 2


def secret_bits(code: dict) -> int:
    """Length of the secret: 128 for repetition; data symbols x (order + 1) bits for Hadamard + Reed-Solomon."""
    if code["kind"] == "repetition":
        return SECRET_BITS
    return code.get("data", RS_DATA) * (code.get("order", HADAMARD_ORDER) + 1)


def code_length(code: dict) -> int:
    return SECRET_BITS * code["repetition"] if code["kind"] == "repetition" else blocks_of(code) * len(hadamard_for(code))


def make_codeword(code: dict, rng: np.random.Generator) -> tuple[np.ndarray, np.ndarray]:
    """(message, codeword bits). For Hadamard, the message is one 7-bit symbol per block:
    the row index (6 bits) and a sign bit. The 32 symbols stand for a Reed-Solomon codeword."""
    if code["kind"] == "repetition":
        secret = rng.integers(0, 2, SECRET_BITS)
        return secret, np.repeat(secret, code["repetition"])
    hadamard = hadamard_for(code)
    rows = rng.integers(0, len(hadamard), blocks_of(code))
    signs = rng.integers(0, 2, blocks_of(code))
    bits = ((hadamard[rows] < 0).astype(int) ^ signs[:, None]).ravel()
    return np.stack([rows, signs], axis=1), bits


def decode(code: dict, noisy: np.ndarray, confidence: np.ndarray, message: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    """Soft decoding of many attempts at once. noisy = commitment XOR login bits (attempts x length).
    Returns (unlocked, wrong units): wrong secret bits for repetition, wrong blocks for Hadamard."""
    soft = np.where(noisy == 1, -1.0, 1.0) * confidence  # > 0 means "this codeword bit is 0"

    if code["kind"] == "repetition":
        r = code["repetition"]
        decoded = (soft.reshape(len(soft), SECRET_BITS, r).sum(axis=2) < 0).astype(int)
        wrong = (decoded != message[None, :]).sum(axis=1)
        return wrong == 0, wrong

    hadamard = hadamard_for(code)
    spectrum = soft.reshape(len(soft), blocks_of(code), len(hadamard)) @ hadamard  # fast Hadamard transform
    rows = np.abs(spectrum).argmax(axis=2)
    signs = (np.take_along_axis(spectrum, rows[..., None], axis=2)[..., 0] < 0).astype(int)
    wrong = ((rows != message[None, :, 0]) | (signs != message[None, :, 1])).sum(axis=1)
    return wrong <= correctable_blocks(code), wrong


def fit_transform(name: str, background: np.ndarray):
    """Feature transform fitted on other people's crops only."""
    if name == "none":
        return lambda f: f
    mean = background.mean(axis=0)
    if name == "center":
        return lambda f: _unit(f - mean)
    k = int(name.split("-")[1])
    _, s, vt = np.linalg.svd(background - mean, full_matrices=False)
    scale = s[:k] / np.sqrt(len(background) - 1)
    basis = vt[:k] / scale[:, None]
    return lambda f: _unit((f - mean) @ basis.T)


def _unit(f: np.ndarray) -> np.ndarray:
    return f / np.linalg.norm(f, axis=1, keepdims=True)


def evaluate_fold(features: np.ndarray, all_projections: np.ndarray, fold: dict, code: dict, enroll_count: int, impostor_cap: int, seed: int, check: bool) -> dict:
    """Enroll every identity of the fold, then genuine and impostor attempts within the fold."""
    projections = all_projections[:, : code["projections"]]  # the first N hyperplanes, same as N projections from the seed
    length = code_length(code)
    rng, pick = np.random.default_rng(seed), np.random.default_rng(seed + 1)
    names = list(fold)
    owner = np.concatenate([[i] * len(fold[n]["probes"]) for i, n in enumerate(names)])
    probes = np.concatenate([fold[n]["probes"] for n in names])
    out = {k: [] for k in ("gen_ok", "gen_ber", "imp_ok", "imp_ber")}

    for i, name in enumerate(names):
        enroll = projections[fold[name]["order"][:enroll_count]]
        mean, std = enroll.mean(axis=0), enroll.std(axis=0)
        indices = np.sort(np.argsort(-np.abs(mean) / (std + 1e-6))[:length])
        message, codeword = make_codeword(code, rng)
        commitment = codeword ^ (mean[indices] > 0)

        others = probes[owner != i]
        if impostor_cap and len(others) > impostor_cap:
            others = pick.choice(others, impostor_cap, replace=False)

        for kind, attempts in (("gen", fold[name]["probes"]), ("imp", others)):
            login = projections[attempts][:, indices]
            noisy = commitment[None, :] ^ (login > 0)
            ok, _ = decode(code, noisy, np.abs(login) / 1e-6, message)  # one photo: std = 0, as on the website
            out[f"{kind}_ok"].append(ok)
            out[f"{kind}_ber"].append((noisy != codeword[None, :]).mean(axis=1))

        if check and code["kind"] == "repetition" and code["projections"] == ev.PROJECTION_COUNT and i < 3:
            # Must give exactly what evaluate.py (the website port) gives.
            extractor = ev.FuzzyExtractor(features.shape[1], code["repetition"])
            helper = {"indices": indices, "commitment": commitment, "secret": message}
            for j in list(fold[name]["probes"][:2]) + list(others[:2]):
                same_ok, same_errors = extractor.reproduce(features[j : j + 1], helper, soft=True)
                login = projections[j : j + 1][:, indices]
                ok, _ = decode(code, commitment[None, :] ^ (login > 0), np.abs(login) / 1e-6, message)
                assert same_ok == bool(ok[0]), "decoder differs from evaluate.py"
                assert same_errors == int(((commitment ^ (login[0] > 0)) != codeword).sum()), "bit errors differ from evaluate.py"

    return {k: np.concatenate(v) for k, v in out.items()}


def summarize(weights: str, transform: str, code_name: str, enroll_count: int, r: dict) -> dict:
    _, _, _, ber_eer, _ = ed.ber_roc(r["gen_ber"], r["imp_ber"])
    accepts = int(r["imp_ok"].sum())
    return {
        "weights": weights,
        "transform": transform,
        "code": code_name,
        "enroll_photos": enroll_count,
        "frr_percent": round((1 - r["gen_ok"].mean()) * 100, 2),
        "far_percent": round(r["imp_ok"].mean() * 100, 4),
        "far_upper95_percent": round(ed.far_upper_bound(accepts, len(r["imp_ok"])) * 100, 4),
        "impostor_accepts": accepts,
        "genuine_attempts": len(r["gen_ok"]),
        "impostor_attempts": len(r["imp_ok"]),
        "genuine_ber_mean_percent": round(r["gen_ber"].mean() * 100, 2),
        "impostor_ber_mean_percent": round(r["imp_ber"].mean() * 100, 2),
        "impostor_ber_p1_percent": round(np.percentile(r["imp_ber"], 1) * 100, 2),
        "ber_eer_percent": round(ber_eer * 100, 2),
    }


def self_test(codes: dict | None = None) -> None:
    """Decoders on synthetic codewords: no noise must always open, and the Hadamard + Reed-Solomon
    code must correct far more random bit errors than repetition 5."""
    rng = np.random.default_rng(7)
    for name, code in (codes or CODES).items():
        for flip in (0.0, 0.10, 0.20, 0.25, 0.30, 0.50):
            message, codeword = make_codeword(code, rng)
            noise = rng.random((400, len(codeword))) < flip
            # noisy = commitment XOR login bits = codeword XOR (bits that flipped since enrollment)
            ok, _ = decode(code, codeword[None, :] ^ noise, np.ones((400, len(codeword))), message)
            print(f"  self-test {name:<11} {flip * 100:>4.0f}% random bit errors: opens {ok.mean() * 100:5.1f}%")
            if flip == 0:
                assert ok.all(), f"{name} fails without noise"
            if flip == 0.5:
                assert ok.mean() < 0.01, f"{name} opens on pure noise"


def plot(out: Path, rows: list[dict], best: dict, baseline: dict, results: dict) -> list[str]:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    names = []
    fig, axes = plt.subplots(1, 2, figsize=(12, 4))
    for ax, (title, row) in zip(axes, (("Website sekarang", baseline), ("Perbaikan terbaik", best))):
        r = results[(row["weights"], row["transform"], row["code"], row["enroll_photos"])]
        bins = np.linspace(0, 70, 71)
        ax.hist(r["imp_ber"] * 100, bins=bins, density=True, alpha=0.6, color="#c0504d", label="orang lain (penyusup)")
        ax.hist(r["gen_ber"] * 100, bins=bins, density=True, alpha=0.6, color="#4f81bd", label="pemilik asli")
        ax.axvline(50, ls=":", color="grey", lw=0.8)
        ax.set_xlabel("persentase bit yang salah")
        ax.set_ylabel("kepadatan")
        ax.set_title(f"{title}\n{nice(row['transform'])}, {nice(row['code'])}, daftar {row['enroll_photos']} foto")
        ax.legend()
    fig.tight_layout()
    fig.savefig(out / "perbaikan_distribusi.png", dpi=150)
    plt.close(fig)
    names.append("perbaikan_distribusi.png")

    shown = [r for r in rows if r["weights"] == best["weights"] and r["enroll_photos"] == best["enroll_photos"]]
    transforms = list(dict.fromkeys(r["transform"] for r in shown))
    codes = list(dict.fromkeys(r["code"] for r in shown))
    fig, axes = plt.subplots(1, 2, figsize=(13, 4.5))
    width = 0.8 / len(codes)
    for c, code_name in enumerate(codes):
        values = {r["transform"]: r for r in shown if r["code"] == code_name}
        x = np.arange(len(transforms)) + c * width
        axes[0].bar(x, [values[t]["frr_percent"] for t in transforms], width, label=nice(code_name))
        axes[1].bar(x, [max(values[t]["far_percent"], 1e-4) for t in transforms], width, label=nice(code_name))
    for ax, title in zip(axes, ("Pemilik asli ditolak (%)", "Penyusup diterima (%), skala log")):
        ax.set_xticks(np.arange(len(transforms)) + 0.4 - width / 2, [nice(t) for t in transforms])
        ax.set_title(f"{title}\nbobot {nice(best['weights'])}, daftar {best['enroll_photos']} foto", fontsize=10)
        ax.legend()
    axes[1].set_yscale("log")
    axes[0].set_ylim(0, 100)
    fig.tight_layout()
    fig.savefig(out / "perbaikan_ringkas.png", dpi=150)
    plt.close(fig)
    names.append("perbaikan_ringkas.png")
    return names


def pct(value: float, digits: int = 1) -> str:
    return f"{value:.{digits}f}".replace(".", ",") + "%"


def write_report(out: Path, args: argparse.Namespace, rows: list[dict], best: dict, baseline: dict, split: dict, runtime: float) -> None:
    def describe(r: dict) -> str:
        return (f"{pct(r['frr_percent'])} pemilik asli ditolak, {pct(r['far_percent'], 4)} percobaan penyusup diterima "
                f"({r['impostor_accepts']} dari {r['impostor_attempts']}; batas atas keyakinan 95%: {pct(r['far_upper95_percent'], 4)})")

    transform_text = {
        "none": "tanpa perubahan (seperti website)",
        "center": "pemusatan: dikurangi fitur rata-rata orang lain",
        **{t: f"pemusatan + perataan ke {t.split('-')[1]} arah utama" for t in args.transforms if t.startswith("white-")},
    }
    code_text = {
        "rep5-2048": "kode pengulangan 5 kali, 640 bit dari 2048 proyeksi (website)",
        "rep16-4096": "kode pengulangan 16 kali, 2048 bit dari 4096 proyeksi (pembanding)",
        "had-rs": "kode Hadamard per blok 64 bit + kode Reed-Solomon, 2048 bit dari 4096 proyeksi",
    }
    lines = [
        "# Uji perbaikan pipeline periokular pada dataset foto publik",
        "",
        f"Dibuat otomatis oleh `research/eval_improvements.py` ({time.strftime('%Y-%m-%d %H:%M')}, waktu jalan {runtime / 60:.1f} menit). "
        "Website tidak diubah.",
        "",
        "## Ringkasan",
        "",
        f"- **Website sekarang** (daftar {baseline['enroll_photos']} foto): {describe(baseline)}. "
        f"Rata-rata bit yang salah: pemilik asli {pct(baseline['genuine_ber_mean_percent'])}, orang lain {pct(baseline['impostor_ber_mean_percent'])}.",
        f"- **Perbaikan terbaik** ({transform_text[best['transform']]}; {code_text[best['code']]}; bobot fitur {nice(best['weights'])}; "
        f"daftar {best['enroll_photos']} foto): {describe(best)}. Rata-rata bit yang salah: pemilik asli "
        f"{pct(best['genuine_ber_mean_percent'])}, orang lain {pct(best['impostor_ber_mean_percent'])}.",
        "",
    ]
    if args.notes:
        lines += [args.notes.read_text(encoding="utf-8").strip(), ""]
    lines += [
        "## Apa yang diuji",
        "",
        "Perubahan fitur sebelum diubah menjadi bit (dihitung hanya dari foto orang lain):",
        "",
        *[f"- {nice(t)}: {transform_text[t]}" for t in args.transforms],
        "",
        "Kode koreksi kesalahan (rahasia sekitar 128 bit, cara menimbang bit sama dengan website):",
        "",
        *[f"- {nice(c)}: {code_text[c]}" for c in args.codes],
        "",
        "Kode Reed-Solomon tidak dijalankan secara penuh, tetapi disimulasikan persis sesuai kemampuannya: kunci terbuka bila paling "
        f"banyak {RS_CORRECTABLE} dari {RS_LENGTH} blok Hadamard salah dibaca. Pemilihan bit tetap seperti website (bit paling stabil). "
        "Setelah pemusatan, bit yang stabil sekaligus berarti bit yang berbeda dari kebanyakan orang.",
        "",
        f"Orang dibagi dua kelompok ({len(split)} orang, sama seperti laporan utama). Tiap kelompok diuji terhadap dirinya sendiri dengan "
        "statistik dari luar kelompok, sehingga tidak ada yang dihitung dari orang yang sedang diuji. Semua baris memakai percobaan yang sama.",
        "",
        "## Semua hasil",
        "",
        "Diurutkan dari pemilik asli ditolak paling sedikit, di antara yang tidak ada penyusup diterima; lalu sisanya.",
        "",
        "| Bobot fitur | Perubahan fitur | Kode | Daftar | Pemilik asli ditolak | Penyusup diterima | Batas atas 95% | Bit salah pemilik asli | Bit salah orang lain | Kesalahan setara |",
        "|---|---|---|---:|---:|---:|---:|---:|---:|---:|",
    ]
    for r in sorted(rows, key=lambda r: (r["impostor_accepts"] > 0, r["frr_percent"])):
        lines.append(
            f"| {nice(r['weights'])} | {nice(r['transform'])} | {nice(r['code'])} | {r['enroll_photos']} | {pct(r['frr_percent'])} | {pct(r['far_percent'], 4)} | "
            f"{pct(r['far_upper95_percent'], 4)} | {pct(r['genuine_ber_mean_percent'])} | {pct(r['impostor_ber_mean_percent'])} | {pct(r['ber_eer_percent'])} |"
        )
    lines += [
        "",
        "\"Kesalahan setara\": titik ketika persentase pemilik asli ditolak sama dengan persentase penyusup diterima, bila batas bit salah "
        "boleh dipilih bebas. Makin kecil, makin mudah keduanya dibedakan.",
        "",
        "![Distribusi bit salah](perbaikan_distribusi.png)",
        "",
        "![Ringkasan](perbaikan_ringkas.png)",
        "",
        "## Keterbatasan",
        "",
        "- Tetap foto diam (satu foto per percobaan masuk), bukan 15 sampai 40 gambar kamera seperti di website, jadi angka penolakan "
        "pemilik asli di sini pesimistis.",
        "- Statistik pemusatan dan perataan dihitung dari foto dataset ini (orang lain). Di website, statistik itu harus dikirim sebagai "
        "angka tetap, dan sebaiknya dihitung dari data yang boleh dipakai untuk produk.",
        "- Kode Reed-Solomon disimulasikan, belum diimplementasikan di JavaScript.",
        "- Ketahanan terhadap foto atau layar palsu tidak diuji.",
        "",
    ]
    (out / "perbaikan_lfw.md").write_text("\n".join(lines), encoding="utf-8")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--out", type=Path, default=HERE / "results/lfw")
    parser.add_argument("--min-photos", type=int, default=6)
    parser.add_argument("--max-probes", type=int, default=10)
    parser.add_argument("--impostor-cap", type=int, default=1000)
    parser.add_argument("--enroll", type=int, nargs="+", default=[3, 5])
    parser.add_argument("--weights", nargs="+", choices=list(ed.WEIGHT_GRID), default=[ed.WEBSITE_LABEL, "lcn+lbp 0.5/0/0.5"])
    parser.add_argument("--transforms", nargs="+", default=["none", "center", "white-64", "white-128", "white-256"])
    parser.add_argument("--codes", nargs="+", choices=list(CODES), default=list(CODES))
    parser.add_argument("--seed", type=int, default=0)
    parser.add_argument("--notes", type=Path, help="hand-written markdown inserted after the summary")
    parser.add_argument("--copy-to", type=Path)
    parser.add_argument("--self-test", action="store_true", help="only run the decoder self-test")
    args = parser.parse_args()

    print("decoder self-test:")
    self_test()
    if args.self_test:
        return

    started = time.time()
    cache = args.out / "crops.npz"
    if not cache.exists():
        raise SystemExit(f"{cache} not found: run eval_dataset.py first.")
    data = dict(np.load(cache, allow_pickle=False))
    identities = data["identities"]
    split = ed.split_protocol(identities, args.min_photos, max(args.enroll), args.max_probes, args.seed)
    names = list(split)
    folds = [{n: split[n] for n in names[0::2]}, {n: split[n] for n in names[1::2]}]
    crops = data["crops"].astype(np.float32) / 255
    print(f"{len(split)} identities, {len(crops)} crops")

    rows: list[dict] = []
    results: dict = {}

    for weights in args.weights:
        t = time.time()
        extract = ev.fusion_extractor(ed.WEIGHT_GRID[weights])
        features = np.stack([extract(c) for c in crops])
        print(f"\n[{weights}] features {features.shape} in {time.time() - t:.0f}s", flush=True)

        for transform in args.transforms:
            per_fold = []
            for fold in folds:
                background = features[~np.isin(identities, list(fold))]
                transformed = fit_transform(transform, background)(features)
                planes = np.random.default_rng(PLANE_SEED).standard_normal((4096, transformed.shape[1]))
                per_fold.append((fold, transformed, transformed @ planes.T))

            for code_name in args.codes:
                for enroll_count in args.enroll:
                    parts = [
                        evaluate_fold(f, p, fold, CODES[code_name], enroll_count, args.impostor_cap, args.seed + k, check=(not rows and k == 0))
                        for k, (fold, f, p) in enumerate(per_fold)
                    ]
                    r = {key: np.concatenate([part[key] for part in parts]) for key in parts[0]}
                    results[(weights, transform, code_name, enroll_count)] = r
                    row = summarize(weights, transform, code_name, enroll_count, r)
                    rows.append(row)
                    print(
                        f"  {transform:<10} {code_name:<11} enroll {enroll_count}: ditolak {row['frr_percent']:>6}%  "
                        f"penyusup {row['far_percent']}% ({row['impostor_accepts']}/{row['impostor_attempts']})  "
                        f"bit salah asli {row['genuine_ber_mean_percent']}% lain {row['impostor_ber_mean_percent']}%  setara {row['ber_eer_percent']}%",
                        flush=True,
                    )
            ed.write_csv(args.out / "perbaikan.csv", rows)

    baseline = next(r for r in rows if r["weights"] == ed.WEBSITE_LABEL and r["transform"] == "none" and r["code"] == "rep5-2048" and r["enroll_photos"] == max(args.enroll))
    safe = [r for r in rows if r["impostor_accepts"] == 0] or rows
    best = min(safe, key=lambda r: (r["frr_percent"], r["ber_eer_percent"]))
    plots = plot(args.out, rows, best, baseline, results)
    write_report(args.out, args, rows, best, baseline, split, time.time() - started)
    print(f"\nreport: {args.out / 'perbaikan_lfw.md'}")

    if args.copy_to:
        args.copy_to.mkdir(parents=True, exist_ok=True)
        for name in ["perbaikan_lfw.md", "perbaikan.csv", *plots]:
            shutil.copy2(args.out / name, args.copy_to / name)
        print(f"copied to {args.copy_to}")


if __name__ == "__main__":
    main()
