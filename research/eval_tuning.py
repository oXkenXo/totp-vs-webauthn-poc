"""Push the error rates of the periocular pipeline as low as possible on LFW, honestly.

Builds on eval_improvements.py (whitening + Hadamard / Reed-Solomon code). The remaining problem
there: a genuine login photo still had 34-36% wrong bits, the code corrects ~25-28%. This script
combines levers on both sides of that gap:

Features (all statistics fitted on other people only, see folds):
  white-K      centre + PCA whitening to K dimensions (best of eval_improvements.py)
  wccn-256     whitening to 256, then within-person whitening: directions in which the SAME
               person varies (light, pose, expression) are shrunk. Linear statistics from the
               identity labels of other people in the public dataset; no neural network.
  lda-K        wccn-256, then only the K directions that separate people best
Bit selection:
  own          stability from the person's own enrollment photos (the website)
  pooled       stability from many people: |enrolled mean| / within-person spread measured on
               other people, more reliable than a spread from 5 photos
Shifts:
  plain        one photo = one sample (as before)
  shift        every photo also shifted 1 pixel left/right/up/down (5 versions); enrollment and
               login average them like camera frames, confidence = |mean| / spread
Codes (Hadamard blocks soft decoded + Reed-Solomon simulated as bounded-distance decoding):
  had6-rs19    64-bit blocks, 32 blocks, 133-bit secret, corrects 6 wrong blocks (as before)
  had6-rs13    64-bit blocks, 32 blocks,  91-bit secret, corrects 9 wrong blocks
  had7-rs16    128-bit blocks, 32 blocks, 128-bit secret, corrects 8 wrong blocks

Honest selection: identities are split into two halves (folds). For several limits on how many
impostor attempts may open an account (strict ... no worse than the website now), the setting is
chosen ONLY from the results on the other half (fewest genuine rejections within the limit there),
then reported on this half. "Best in hindsight" is shown too, but it is optimistic.

Usage (from the repository root, after eval_dataset.py created the crop cache):
    research/.venv/Scripts/python -I research/eval_tuning.py --copy-to D:/projects/laporan-lfw
"""

from __future__ import annotations

import argparse
import itertools
import pickle
import shutil
import sys
import time
from pathlib import Path

import cv2
import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))  # python -I does not add the script folder; the research folder is trusted.

import eval_dataset as ed  # noqa: E402
import eval_improvements as ei  # noqa: E402
import evaluate as ev  # noqa: E402

# From strict to lenient: more Reed-Solomon data symbols = longer secret, fewer wrong blocks corrected.
CODES = {
    "had6-rs27": {"kind": "hadamard", "order": 6, "blocks": 32, "data": 27, "projections": 4096},
    "had6-rs23": {"kind": "hadamard", "order": 6, "blocks": 32, "data": 23, "projections": 4096},
    "had6-rs19": {"kind": "hadamard", "order": 6, "blocks": 32, "data": 19, "projections": 4096},
    "had6-rs13": {"kind": "hadamard", "order": 6, "blocks": 32, "data": 13, "projections": 4096},
    "had7-rs22": {"kind": "hadamard", "order": 7, "blocks": 32, "data": 22, "projections": 8192},
    "had7-rs16": {"kind": "hadamard", "order": 7, "blocks": 32, "data": 16, "projections": 8192},
}
MAX_PROJECTIONS = max(c["projections"] for c in CODES.values())
SHIFTS = [(0, 0), (1, 0), (-1, 0), (0, 1), (0, -1)]
PCA_DIMENSIONS = 256
WITHIN_REGULARIZATION = 0.05  # added to the within-person covariance (total variance per direction is 1)

NAMES = {
    "own": "kestabilan dari foto pendaftaran sendiri (website)",
    "pooled": "kestabilan dari data banyak orang",
    "plain": "tanpa geseran",
    "shift": "geser 1 piksel (5 versi)",
    "wccn-256": "perataan dalam-orang 256 arah",
}


def nice(key: str) -> str:
    if key in CODES:
        code = CODES[key]
        return (f"Hadamard {2 ** code['order']} bit + Reed-Solomon, rahasia {ei.secret_bits(code)} bit, "
                f"memperbaiki {ei.correctable_blocks(code)} dari {code['blocks']} blok")
    if key.startswith("lda-"):
        return f"perataan dalam-orang + {key.split('-')[1]} arah pembeda"
    return NAMES.get(key, ei.nice(key))


def shifted_versions(crop: np.ndarray) -> list[np.ndarray]:
    h, w = crop.shape
    return [
        cv2.warpAffine(crop, np.float32([[1, 0, dx], [0, 1, dy]]), (w, h), borderMode=cv2.BORDER_REPLICATE)
        for dx, dy in SHIFTS
    ]


def fit_linear(name: str, background: np.ndarray, labels: np.ndarray):
    """Linear feature transform fitted on other people's crops (and their identity labels)."""
    background = background.astype(np.float64)
    if name.startswith("white-"):
        return ei.fit_transform(name, background)

    mean = background.mean(axis=0)
    _, s, vt = np.linalg.svd(background - mean, full_matrices=False)
    basis = vt[:PCA_DIMENSIONS] / (s[:PCA_DIMENSIONS] / np.sqrt(len(background) - 1))[:, None]
    whitened = (background - mean) @ basis.T

    people, index, counts = np.unique(labels, return_inverse=True, return_counts=True)
    person_mean = np.zeros((len(people), PCA_DIMENSIONS))
    np.add.at(person_mean, index, whitened)
    person_mean /= counts[:, None]
    repeated = counts[index] >= 2
    residual = (whitened - person_mean[index])[repeated]
    within = residual.T @ residual / len(residual) + WITHIN_REGULARIZATION * np.eye(PCA_DIMENSIONS)
    values, vectors = np.linalg.eigh(within)
    within_whitening = vectors / np.sqrt(values)[None, :]
    projection = basis.T @ within_whitening

    if name.startswith("lda-"):
        k = int(name.split("-")[1])
        centres = (person_mean @ within_whitening)[counts >= 2]
        _, _, vt_between = np.linalg.svd(centres - centres.mean(axis=0), full_matrices=False)
        projection = projection @ vt_between[:k].T

    return lambda f: ei._unit((f - mean) @ projection)


def login_statistics(projections: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    """Per photo: mean projection over its versions and the website's confidence |mean| / spread.
    With one version the spread is 0 and the confidence is |mean| / 1e-6, as on the website."""
    mean = projections.mean(axis=1)
    spread = projections.std(axis=1) if projections.shape[1] > 1 else 0.0
    return mean, np.abs(mean) / (spread + 1e-6)


def pooled_spread(mean: np.ndarray, labels: np.ndarray, rows: np.ndarray) -> np.ndarray:
    """Within-person spread of every projection, measured on other people (rows) with 2+ photos."""
    people, index, counts = np.unique(labels[rows], return_inverse=True, return_counts=True)
    values = mean[rows].astype(np.float64)
    sums = np.zeros((len(people), values.shape[1]))
    np.add.at(sums, index, values)
    residual = values - (sums / counts[:, None])[index]
    keep = counts[index] >= 2
    dof = keep.sum() - (counts >= 2).sum()
    return np.sqrt((residual[keep] ** 2).sum(axis=0) / dof)


def evaluate_fold(projections: np.ndarray, mean: np.ndarray, confidence: np.ndarray, pooled: np.ndarray, fold: dict, code: dict, selection: str, enroll_count: int, seed: int) -> dict:
    """Same enrollment / login flow as eval_improvements.evaluate_fold, with the levers above."""
    count = code["projections"]
    length = ei.code_length(code)
    rng = np.random.default_rng(seed)
    names = list(fold)
    owner = np.concatenate([[i] * len(fold[n]["probes"]) for i, n in enumerate(names)])
    probes = np.concatenate([fold[n]["probes"] for n in names])
    out = {k: [] for k in ("gen_ok", "gen_ber", "imp_ok", "imp_ber")}

    for i, name in enumerate(names):
        enroll = projections[fold[name]["order"][:enroll_count], :, :count].reshape(-1, count)
        enrolled_mean = enroll.mean(axis=0)
        spread = enroll.std(axis=0) if selection == "own" else pooled[:count]
        indices = np.sort(np.argsort(-np.abs(enrolled_mean) / (spread + 1e-6))[:length])
        message, codeword = ei.make_codeword(code, rng)
        commitment = codeword ^ (enrolled_mean[indices] > 0)

        for kind, attempts in (("gen", fold[name]["probes"]), ("imp", probes[owner != i])):
            rows_cols = np.ix_(attempts, indices)
            noisy = commitment[None, :] ^ (mean[rows_cols] > 0)
            ok, _ = ei.decode(code, noisy, confidence[rows_cols], message)
            out[f"{kind}_ok"].append(ok)
            out[f"{kind}_ber"].append((noisy != codeword[None, :]).mean(axis=1))

    return {k: np.concatenate(v) for k, v in out.items()}


def prepare(features: np.ndarray, identities: np.ndarray, transform: str, fold_set: dict, shift: str):
    """Fit the transform on everyone outside the fold, project all crops, login statistics, pooled spread."""
    outside = ~np.isin(identities, list(fold_set))
    transformer = fit_linear(transform, features[outside, 0], identities[outside])
    versions = features.shape[1] if shift == "shift" else 1
    flat = transformer(features[:, :versions].reshape(-1, features.shape[2]).astype(np.float64)).astype(np.float32)
    planes = np.random.default_rng(ei.PLANE_SEED).standard_normal((MAX_PROJECTIONS, flat.shape[1])).astype(np.float32)
    projections = (flat @ planes.T).reshape(len(features), versions, MAX_PROJECTIONS)
    mean, confidence = login_statistics(projections)
    return projections, mean, confidence, pooled_spread(mean, identities, np.flatnonzero(outside))


def merge(parts: list[dict]) -> dict:
    return {k: np.concatenate([p[k] for p in parts]) for k in parts[0]}


def summarize(config: tuple, r: dict) -> dict:
    weights, transform, shift, selection, code_name = config
    _, _, _, ber_eer, _ = ed.ber_roc(r["gen_ber"], r["imp_ber"])
    accepts = int(r["imp_ok"].sum())
    return {
        "weights": weights, "transform": transform, "shift": shift, "selection": selection, "code": code_name,
        "secret_bits": ei.secret_bits(CODES[code_name]),
        "frr_percent": round((1 - r["gen_ok"].mean()) * 100, 2),
        "far_percent": round(r["imp_ok"].mean() * 100, 4),
        "far_upper95_percent": round(ed.far_upper_bound(accepts, len(r["imp_ok"])) * 100, 4),
        "impostor_accepts": accepts,
        "genuine_attempts": len(r["gen_ok"]), "impostor_attempts": len(r["imp_ok"]),
        "genuine_ber_mean_percent": round(r["gen_ber"].mean() * 100, 2),
        "impostor_ber_mean_percent": round(r["imp_ber"].mean() * 100, 2),
        "ber_eer_percent": round(ber_eer * 100, 2),
    }


# Limits on the share of impostor attempts that may open an account (percent). The website now lets in 1.15%.
OPERATING_POINTS = [
    ("ketat", 0.005),
    ("seimbang", 0.05),
    ("longgar", 0.5),
    ("tidak lebih buruk dari website", 1.15),
]
WEBSITE_NOW = {"frr_percent": 74.55, "far_percent": 1.1494, "impostor_accepts": 782, "impostor_attempts": 68034}


def choose(results: dict, fold: int, max_far_percent: float) -> tuple:
    """Fewest genuine rejections on `fold` among settings that let in at most `max_far_percent` of
    impostor attempts there; if none does, the setting that lets in the fewest."""
    def key(config):
        r = results[config][fold]
        far = r["imp_ok"].mean() * 100
        return (far > max_far_percent, far if far > max_far_percent else 0, 1 - r["gen_ok"].mean())
    return min(results, key=key)


def pct(value: float, digits: int = 1) -> str:
    return f"{value:.{digits}f}".replace(".", ",") + "%"


def describe(config: tuple) -> str:
    weights, transform, shift, selection, code_name = config
    return f"bobot {nice(weights)}; {nice(transform)}; {nice(shift)}; {nice(selection)}; {nice(code_name)}"


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--out", type=Path, default=HERE / "results/lfw")
    parser.add_argument("--min-photos", type=int, default=6)
    parser.add_argument("--max-probes", type=int, default=10)
    parser.add_argument("--enroll", type=int, default=5)
    parser.add_argument("--more-enroll", type=int, default=10, help="also test this many enrollment photos for the chosen settings")
    parser.add_argument("--weights", nargs="+", choices=list(ed.WEIGHT_GRID), default=[ed.WEBSITE_LABEL, "lcn+lbp 0.5/0/0.5"])
    parser.add_argument("--transforms", nargs="+", default=["white-256", "wccn-256", "lda-128", "lda-96", "lda-64"])
    parser.add_argument("--shifts", nargs="+", choices=["plain", "shift"], default=["plain"])
    parser.add_argument("--selections", nargs="+", choices=["own", "pooled"], default=["own", "pooled"])
    parser.add_argument("--codes", nargs="+", choices=list(CODES), default=list(CODES))
    parser.add_argument("--seed", type=int, default=0)
    parser.add_argument("--notes", type=Path)
    parser.add_argument("--copy-to", type=Path)
    parser.add_argument("--self-test", action="store_true")
    parser.add_argument("--reuse", action="store_true", help="reuse penyetelan_hasil.pkl from an earlier run (only the report is rebuilt)")
    args = parser.parse_args()

    print("decoder self-test:")
    ei.self_test({k: CODES[k] for k in args.codes})
    if args.self_test:
        return

    started = time.time()
    data = dict(np.load(args.out / "crops.npz", allow_pickle=False))
    identities = data["identities"]
    crops = data["crops"].astype(np.float32) / 255
    split = ed.split_protocol(identities, args.min_photos, args.enroll, args.max_probes, args.seed)
    names = list(split)
    folds = [{n: split[n] for n in names[0::2]}, {n: split[n] for n in names[1::2]}]
    more_split = ed.split_protocol(identities, args.more_enroll + 1, args.more_enroll, args.max_probes, args.seed)
    more_names = list(more_split)
    more_folds = [{n: more_split[n] for n in more_names[0::2]}, {n: more_split[n] for n in more_names[1::2]}]
    print(f"{len(split)} identities, {len(crops)} crops; {len(more_split)} identities with >= {args.more_enroll + 1} photos")

    results: dict[tuple, list[dict]] = {}
    feature_cache: dict[str, np.ndarray] = {}
    cache_file = args.out / "penyetelan_hasil.pkl"
    if args.reuse and cache_file.exists():
        with open(cache_file, "rb") as handle:  # written by this script, never by the dataset
            results = pickle.load(handle)
        print(f"reusing {len(results)} settings from {cache_file}")

    for weights in args.weights:
        t = time.time()
        extract = ev.fusion_extractor(ed.WEIGHT_GRID[weights])
        versions = len(SHIFTS) if "shift" in args.shifts else 1
        features = np.stack([np.stack([extract(v) for v in shifted_versions(c)[:versions]]) for c in crops]).astype(np.float32)
        feature_cache[weights] = features
        print(f"\n[{weights}] features {features.shape} in {time.time() - t:.0f}s", flush=True)
        if args.reuse and results:
            continue

        for transform, shift in itertools.product(args.transforms, args.shifts):
            for k, fold_set in enumerate(folds):
                projections, mean, confidence, pooled = prepare(features, identities, transform, fold_set, shift)
                for selection, code_name in itertools.product(args.selections, args.codes):
                    config = (weights, transform, shift, selection, code_name)
                    r = evaluate_fold(projections, mean, confidence, pooled, fold_set, CODES[code_name], selection, args.enroll, args.seed + k)
                    results.setdefault(config, []).append(r)

            for config in [c for c in results if c[0] == weights and c[1] == transform and c[2] == shift]:
                row = summarize(config, merge(results[config]))
                print(
                    f"  {transform:<9} {config[2]:<5} {config[3]:<6} {config[4]:<9}: ditolak {row['frr_percent']:>6}%  "
                    f"penyusup {row['far_percent']}% ({row['impostor_accepts']}/{row['impostor_attempts']})  "
                    f"bit salah asli {row['genuine_ber_mean_percent']}% lain {row['impostor_ber_mean_percent']}%  setara {row['ber_eer_percent']}%",
                    flush=True,
                )

    with open(cache_file, "wb") as handle:
        pickle.dump(results, handle)
    rows = [summarize(c, merge(r)) for c, r in results.items()]
    ed.write_csv(args.out / "penyetelan.csv", rows)

    operating = []
    for label, limit in OPERATING_POINTS:
        chosen = [choose(results, 1 - f, limit) for f in range(2)]  # chosen on the OTHER half
        honest = merge([results[chosen[f]][f] for f in range(2)])
        frontier = [c for c in results if merge(results[c])["imp_ok"].mean() * 100 <= limit]
        hindsight = min(frontier or results, key=lambda c: 1 - merge(results[c])["gen_ok"].mean())
        operating.append({
            "label": label, "limit": limit, "chosen": chosen, "honest": honest, "honest_row": summarize(chosen[0], honest),
            "hindsight": hindsight, "hindsight_row": summarize(hindsight, merge(results[hindsight])),
        })
        print(f"\n{label} (at most {limit}% impostors):")
        for f, config in enumerate(chosen):
            r = results[config][f]
            print(f"  half {f}: {config}: rejected {(1 - r['gen_ok'].mean()) * 100:.2f}%  impostors {int(r['imp_ok'].sum())}/{len(r['imp_ok'])}")
        row = operating[-1]["honest_row"]
        print(f"  honest: rejected {row['frr_percent']}%  impostors {row['impostor_accepts']}/{row['impostor_attempts']}")
        row = operating[-1]["hindsight_row"]
        print(f"  hindsight: {hindsight}: rejected {row['frr_percent']}%  impostors {row['impostor_accepts']}")

    more_rows = []
    for config in dict.fromkeys(c for point in operating for c in point["chosen"]):
        weights, transform, shift, selection, code_name = config
        parts = {args.enroll: [], args.more_enroll: []}
        for k, fold_set in enumerate(more_folds):
            projections, mean, confidence, pooled = prepare(feature_cache[weights], identities, transform, fold_set, shift)
            for count in parts:
                parts[count].append(evaluate_fold(projections, mean, confidence, pooled, fold_set, CODES[code_name], selection, count, args.seed + k))
        for count, part in parts.items():
            more_rows.append({**summarize(config, merge(part)), "enroll_photos": count})
            print(f"  more photos {count}: {config}: rejected {more_rows[-1]['frr_percent']}%  impostors {more_rows[-1]['impostor_accepts']}/{more_rows[-1]['impostor_attempts']}")
    ed.write_csv(args.out / "penyetelan_lebih_banyak_foto.csv", more_rows)

    plots = plot(args.out, results, operating)
    write_report(args.out, args, rows, operating, more_rows, time.time() - started)
    print(f"\nreport: {args.out / 'penyetelan_lfw.md'}")

    if args.copy_to:
        args.copy_to.mkdir(parents=True, exist_ok=True)
        for name in ["penyetelan_lfw.md", "penyetelan.csv", "penyetelan_lebih_banyak_foto.csv", *plots]:
            shutil.copy2(args.out / name, args.copy_to / name)
        print(f"copied to {args.copy_to}")


def plot(out: Path, results: dict, operating: list[dict]) -> list[str]:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    fig, ax = plt.subplots(figsize=(8, 5.5))
    points = [(merge(r)["imp_ok"].mean() * 100, (1 - merge(r)["gen_ok"].mean()) * 100) for r in results.values()]
    xs, ys = zip(*points)
    ax.scatter(np.maximum(xs, 1e-3), ys, s=12, color="#9bbbd9", label="semua setelan (dipilih sesudah melihat hasil)")
    ax.scatter([WEBSITE_NOW["far_percent"]], [WEBSITE_NOW["frr_percent"]], s=90, marker="s", color="#c0504d", label="website sekarang", zorder=3)
    honest = [(p["honest_row"]["far_percent"], p["honest_row"]["frr_percent"], p["label"]) for p in operating]
    ax.scatter([max(x, 1e-3) for x, _, _ in honest], [y for _, y, _ in honest], s=80, marker="*", color="#2e7d32", label="titik kerja jujur", zorder=4)
    for x, y, label in honest:
        ax.annotate(label, (max(x, 1e-3), y), textcoords="offset points", xytext=(6, 4), fontsize=8)
    ax.set_xscale("log")
    ax.set_xlim(1e-3, 100)
    ax.set_ylim(0, 100)
    ax.set_xlabel("orang lain diterima (% percobaan), skala log")
    ax.set_ylabel("pemilik asli ditolak (%)")
    ax.set_title("Tukar-menukar: makin kiri dan makin bawah makin baik")
    ax.legend(fontsize=8, loc="upper right")
    fig.tight_layout()
    fig.savefig(out / "penyetelan_titik_kerja.png", dpi=150)
    plt.close(fig)

    balanced = next(p for p in operating if p["label"] == "seimbang")["honest"]
    fig, ax = plt.subplots(figsize=(7, 4))
    bins = np.linspace(0, 70, 71)
    ax.hist(balanced["imp_ber"] * 100, bins=bins, density=True, alpha=0.6, color="#c0504d", label="orang lain (penyusup)")
    ax.hist(balanced["gen_ber"] * 100, bins=bins, density=True, alpha=0.6, color="#4f81bd", label="pemilik asli")
    ax.axvline(50, ls=":", color="grey", lw=0.8)
    ax.set_xlabel("persentase bit yang salah")
    ax.set_ylabel("kepadatan")
    ax.set_title("Titik kerja seimbang (dipilih di separuh lain), daftar 5 foto")
    ax.legend()
    fig.tight_layout()
    fig.savefig(out / "penyetelan_distribusi.png", dpi=150)
    plt.close(fig)
    return ["penyetelan_titik_kerja.png", "penyetelan_distribusi.png"]


def write_report(out: Path, args, rows, operating, more_rows, runtime) -> None:
    lines = [
        "# Penyetelan pipeline periokular pada dataset foto publik",
        "",
        f"Dibuat otomatis oleh `research/eval_tuning.py` ({time.strftime('%Y-%m-%d %H:%M')}, waktu jalan {runtime / 60:.1f} menit). "
        f"Website tidak diubah. Pendaftaran dari {args.enroll} foto, satu foto per percobaan masuk, {len(rows)} setelan diuji.",
        "",
        "## Titik kerja (hasil jujur)",
        "",
        "Untuk tiap batas orang lain yang boleh masuk, setelan dipilih hanya dari hasil separuh orang, lalu diuji pada separuh "
        "lainnya (dan sebaliknya). Angka \"jujur\" di bawah ini adalah gabungan kedua pengujian itu. Angka \"sesudah melihat "
        "hasil\" memilih setelan terbaik dari semua data sekaligus, jadi terlalu optimis.",
        "",
        "| Titik kerja | Batas orang lain masuk | Pemilik asli ditolak (jujur) | Orang lain diterima (jujur) | Pemilik asli ditolak (sesudah melihat hasil) | Orang lain diterima (sesudah melihat hasil) |",
        "|---|---:|---:|---:|---:|---:|",
        f"| Website sekarang | - | {pct(WEBSITE_NOW['frr_percent'])} | {WEBSITE_NOW['impostor_accepts']} dari {WEBSITE_NOW['impostor_attempts']} ({pct(WEBSITE_NOW['far_percent'], 2)}) | - | - |",
    ]
    for p in operating:
        h, b = p["honest_row"], p["hindsight_row"]
        lines.append(
            f"| {p['label']} | {pct(p['limit'], 3)} | {pct(h['frr_percent'])} | {h['impostor_accepts']} dari {h['impostor_attempts']} ({pct(h['far_percent'], 3)}) | "
            f"{pct(b['frr_percent'])} | {b['impostor_accepts']} ({pct(b['far_percent'], 3)}) |"
        )
    lines += ["", "Setelan yang terpilih:", ""]
    for p in operating:
        for f, config in enumerate(p["chosen"]):
            lines.append(f"- {p['label']}, separuh {f + 1}: {describe(config)}")
    lines += ["", "![Titik kerja](penyetelan_titik_kerja.png)", ""]
    if args.notes:
        lines += [args.notes.read_text(encoding="utf-8").strip(), ""]
    lines += [
        "## Lebih banyak foto pendaftaran",
        "",
        f"Hanya orang dengan minimal {args.more_enroll + 1} foto terpakai ({args.more_enroll} untuk daftar, sisanya untuk login); "
        "login memakai foto yang sama untuk kedua ukuran pendaftaran.",
        "",
        "| Setelan | Foto pendaftaran | Pemilik asli ditolak | Orang lain diterima |",
        "|---|---:|---:|---:|",
        *[f"| {describe((r['weights'], r['transform'], r['shift'], r['selection'], r['code']))} | {r['enroll_photos']} | {pct(r['frr_percent'])} | "
          f"{r['impostor_accepts']} dari {r['impostor_attempts']} |" for r in more_rows],
        "",
        "## 25 setelan dengan orang lain diterima paling sedikit (sesudah melihat hasil)",
        "",
        "| Bobot | Perubahan fitur | Pemilihan bit | Kode | Ditolak | Orang lain diterima | Bit salah pemilik | Bit salah orang lain | Kesalahan setara |",
        "|---|---|---|---|---:|---:|---:|---:|---:|",
    ]
    for r in sorted(rows, key=lambda r: (r["impostor_accepts"], r["frr_percent"]))[:25]:
        lines.append(
            f"| {nice(r['weights'])} | {nice(r['transform'])} | {nice(r['selection'])} | {nice(r['code'])} | {pct(r['frr_percent'])} | "
            f"{r['impostor_accepts']} dari {r['impostor_attempts']} | {pct(r['genuine_ber_mean_percent'])} | {pct(r['impostor_ber_mean_percent'])} | "
            f"{pct(r['ber_eer_percent'])} |"
        )
    lines += [
        "",
        f"Semua {len(rows)} setelan ada di `penyetelan.csv`.",
        "",
        "![Distribusi bit salah titik kerja seimbang](penyetelan_distribusi.png)",
        "",
    ]
    (out / "penyetelan_lfw.md").write_text("\n".join(lines), encoding="utf-8")


if __name__ == "__main__":
    main()
