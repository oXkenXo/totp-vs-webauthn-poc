"""Research experiment: lower both errors further with (1) more background photos for the fitted
statistics and (2) richer hand-made features. Python only; the website is not changed.

Background photos are LFW photos that are never used as enrollment or login photos in the test:
people with 2-5 usable photos, plus the photos of tested people that eval_dataset.py left out
(at most 20 photos per person are tested). A tested person's extra photos are only used for the
statistics of the other half, so the statistics never contain the people being tested.

    research/.venv/Scripts/python -I research/eval_features.py --build-background
    research/.venv/Scripts/python -I research/eval_features.py [--notes notes.md] [--copy-to DIR]

Output (research/results/lfw): crops_latar.npz, fitur.csv, fitur_hasil.pkl, fitur_lfw.md, fitur_titik_kerja.png
"""

from __future__ import annotations

import argparse
import csv
import itertools
import pickle
import shutil
import sys
import time
from pathlib import Path

import cv2
import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))  # -I mode does not add the script folder

import eval_dataset as ed  # noqa: E402
import eval_improvements as ei  # noqa: E402
import eval_tuning as et  # noqa: E402
import evaluate as ev  # noqa: E402

# More forgiving codes than eval_tuning tried, for the "both errors under 10%" target. Shorter secret:
# 8 bits per Hadamard-128 block, so 12 data blocks = 96 bits and 10 = 80 bits (nominal).
et.CODES.update({
    "had7-rs12": {"kind": "hadamard", "order": 7, "blocks": 32, "data": 12, "projections": 8192},
    "had7-rs10": {"kind": "hadamard", "order": 7, "blocks": 32, "data": 10, "projections": 8192},
    "had6-rs11": {"kind": "hadamard", "order": 6, "blocks": 32, "data": 11, "projections": 4096},
})

MAX_BACKGROUND_PER_PERSON = 40
LBP_RADII = (1, 2, 3)
LBP_CELLS = (8, 4)  # cells across, down (12 x 12 crop pixels each)


# ---------------------------------------------------------------- 1. background photos

def build_background(args: argparse.Namespace) -> None:
    data = dict(np.load(args.out / "crops.npz", allow_pickle=False))
    used = set(zip(data["identities"].tolist(), data["files"].tolist()))
    failed = {(i, f) for i, f, r in zip(data["drop_identity"].tolist(), data["drop_file"].tolist(), data["drop_reason"].tolist())
              if not r.startswith("subsampel")}
    tested_people = {i for i, _ in used}
    rng = np.random.default_rng(args.seed)
    todo: list[tuple[str, Path]] = []

    for person in sorted(p for p in args.data.iterdir() if p.is_dir()):
        files = sorted(f for f in person.iterdir() if f.suffix.lower() in ed.IMAGE_SUFFIXES)
        files = [f for f in files if (person.name, f.name) not in used and (person.name, f.name) not in failed]
        tested = person.name in tested_people
        if len(files) < (1 if tested else 2):
            continue
        if len(files) > MAX_BACKGROUND_PER_PERSON:
            files = [files[i] for i in sorted(rng.choice(len(files), MAX_BACKGROUND_PER_PERSON, replace=False))]
        todo += [(person.name, f) for f in files]

    print(f"{len(todo)} background photos to crop", flush=True)
    landmarker = ed.create_image_landmarker(args.model, max_faces=2)
    crops, identities, files_out, started = [], [], [], time.time()
    for n, (name, f) in enumerate(todo, 1):
        image = cv2.imread(str(f), cv2.IMREAD_COLOR)
        if image is not None:
            image = cv2.resize(image, None, fx=2.0, fy=2.0, interpolation=cv2.INTER_CUBIC)
            crop, _ = ed.crop_photo(landmarker, image, True)
            if crop is not None:
                crops.append(np.round(crop * 255).astype(np.uint8))
                identities.append(name)
                files_out.append(f.name)
        if n % 500 == 0:
            print(f"  {n}/{len(todo)} ({time.time() - started:.0f}s), usable {len(crops)}", flush=True)
    landmarker.close()

    identities_array = np.array(identities)
    keep = np.isin(identities_array, [i for i, c in zip(*np.unique(identities_array, return_counts=True)) if c >= 2] + list(tested_people))
    np.savez_compressed(args.out / "crops_latar.npz", crops=np.stack(crops)[keep], identities=identities_array[keep], files=np.array(files_out)[keep])
    print(f"saved {keep.sum()} background crops of {len(set(identities_array[keep].tolist()))} people", flush=True)


# ---------------------------------------------------------------- 2. features

def _uniform_lookup() -> np.ndarray:
    """Map 8-bit LBP codes to 59 bins: 58 uniform patterns (at most 2 transitions) + 1 for the rest."""
    lookup, nxt = np.full(256, 58, dtype=np.int64), 0
    for code in range(256):
        bits = [(code >> i) & 1 for i in range(8)]
        if sum(bits[i] != bits[(i + 1) % 8] for i in range(8)) <= 2:
            lookup[code], nxt = nxt, nxt + 1
    return lookup


UNIFORM = _uniform_lookup()


def lbp_histograms(crops: np.ndarray) -> np.ndarray:
    """Multi-scale uniform LBP histograms per cell, square-rooted (Hellinger). crops: (N, H, W) in [0, 1]."""
    blurred = np.stack([cv2.GaussianBlur(c, (3, 3), 0) for c in crops])
    n, h, w = blurred.shape
    cx, cy = LBP_CELLS
    out = []
    for r in LBP_RADII:
        padded = np.pad(blurred, ((0, 0), (r, r), (r, r)), mode="edge")
        centre = padded[:, r:r + h, r:r + w]
        code = np.zeros((n, h, w), dtype=np.int64)
        for bit, (dy, dx) in enumerate([(-r, -r), (-r, 0), (-r, r), (0, r), (r, r), (r, 0), (r, -r), (0, -r)]):
            code |= (padded[:, r + dy:r + dy + h, r + dx:r + dx + w] >= centre).astype(np.int64) << bit
        bins = UNIFORM[code]
        cell = (np.arange(h)[:, None] * cy // h) * cx + (np.arange(w)[None, :] * cx // w)
        flat = (cell[None] * 59 + bins).reshape(n, -1) + (np.arange(n) * cx * cy * 59)[:, None]
        hist = np.bincount(flat.ravel(), minlength=n * cx * cy * 59).reshape(n, cx * cy, 59).astype(np.float64)
        hist /= hist.sum(axis=2, keepdims=True)
        out.append(np.sqrt(hist).reshape(n, -1))
    return np.concatenate(out, axis=1)


HOG = cv2.HOGDescriptor((96, 48), (16, 16), (8, 8), (8, 8), 9)


def hog(crops: np.ndarray) -> np.ndarray:
    """Histograms of oriented gradients (8 x 8 cells, 16 x 16 blocks), square-rooted."""
    return np.sqrt(np.stack([HOG.compute(np.round(c * 255).astype(np.uint8)).ravel() for c in crops]).astype(np.float64))


def website(crops: np.ndarray) -> np.ndarray:
    extract = ev.fusion_extractor(ed.WEIGHT_GRID[ed.WEBSITE_LABEL])
    return np.stack([extract(c) for c in crops]).astype(np.float64)


PARTS = {"website": website, "lbp": lbp_histograms, "hog": hog}

# name -> (parts with weights, average with the mirror image)
FEATURE_SETS = {
    "website": ({"website": 1.0}, False),
    "website+cermin": ({"website": 1.0}, True),
    "lbp": ({"lbp": 1.0}, False),
    "hog": ({"hog": 1.0}, False),
    "lbp+hog": ({"lbp": 1.0, "hog": 1.0}, False),
    "website+lbp+hog": ({"website": 1.0, "lbp": 1.0, "hog": 1.0}, False),
    "website+lbp+hog+cermin": ({"website": 1.0, "lbp": 1.0, "hog": 1.0}, True),
}

NAMES = {
    "website": "fitur website",
    "website+cermin": "fitur website + bayangan cermin",
    "lbp": "histogram tekstur 3 skala",
    "hog": "histogram arah tepi",
    "lbp+hog": "histogram tekstur 3 skala + histogram arah tepi",
    "website+lbp+hog": "fitur website + histogram tekstur 3 skala + histogram arah tepi",
    "website+lbp+hog+cermin": "fitur website + histogram tekstur + histogram arah tepi + bayangan cermin",
    "kecil": "latar kecil (separuh orang lainnya saja, seperti sebelumnya)",
    "besar": "latar besar (ditambah foto yang tidak pernah diuji)",
}


def compute_parts(crops: np.ndarray) -> dict[str, np.ndarray]:
    """Each part, unit-normalized per photo, for the crops and their mirror images."""
    out = {}
    for name, function in PARTS.items():
        for mirrored in (False, True):
            values = function(crops[:, :, ::-1].copy() if mirrored else crops)
            values -= values.mean(axis=1, keepdims=True)
            out[(name, mirrored)] = (values / (np.linalg.norm(values, axis=1, keepdims=True) + 1e-9)).astype(np.float32)
    return out


def assemble(parts: dict, feature_set: str) -> np.ndarray:
    weights, mirror = FEATURE_SETS[feature_set]
    pieces = []
    for name, weight in weights.items():
        value = parts[(name, False)] + (parts[(name, True)] if mirror else 0)
        pieces.append(weight * value / np.linalg.norm(value, axis=1, keepdims=True))
    return np.concatenate(pieces, axis=1)


# ---------------------------------------------------------------- 3. evaluation

def fit_linear(name: str, background: np.ndarray, labels: np.ndarray, pca: int):
    """Same transform as eval_tuning.fit_linear, but the principal directions come from the small
    photo-by-photo matrix instead of a full decomposition (the full one ran out of memory)."""
    if name == "wccn":
        name = f"wccn-{pca}"
    background = background.astype(np.float64)
    mean = background.mean(axis=0)
    centred = background - mean
    values, vectors = np.linalg.eigh(centred @ centred.T)
    top = np.argsort(values)[::-1][:pca]
    s = np.sqrt(np.maximum(values[top], 1e-12))
    vt = (centred.T @ vectors[:, top] / s).T
    basis = vt / (s / np.sqrt(len(background) - 1))[:, None]
    whitened = centred @ basis.T

    people, index, counts = np.unique(labels, return_inverse=True, return_counts=True)
    person_mean = np.zeros((len(people), pca))
    np.add.at(person_mean, index, whitened)
    person_mean /= counts[:, None]
    residual = (whitened - person_mean[index])[counts[index] >= 2]
    within = residual.T @ residual / len(residual) + et.WITHIN_REGULARIZATION * np.eye(pca)
    w_values, w_vectors = np.linalg.eigh(within)
    within_whitening = w_vectors / np.sqrt(w_values)[None, :]
    projection = basis.T @ within_whitening
    if name.startswith("lda-"):
        k = int(name.split("-")[1])
        centres = (person_mean @ within_whitening)[counts >= 2]
        _, _, vt_between = np.linalg.svd(centres - centres.mean(axis=0), full_matrices=False)
        projection = projection @ vt_between[:k].T
    projection = projection.astype(np.float32)
    mean = mean.astype(np.float32)
    return lambda f: ei._unit((f.astype(np.float32) - mean) @ projection)


def prepare(test: np.ndarray, test_ids: np.ndarray, background: np.ndarray, background_ids: np.ndarray, transform: str, pca: int):
    """Fit on background rows only, project the test crops, spread of every projection within a person."""
    transformer = fit_linear(transform, background, background_ids, pca)
    planes = np.random.default_rng(ei.PLANE_SEED).standard_normal((et.MAX_PROJECTIONS, transformer(test[:1].astype(np.float64)).shape[1])).astype(np.float32)
    mean = (transformer(test.astype(np.float64)).astype(np.float32) @ planes.T)
    confidence = np.abs(mean) / 1e-6

    people, index, counts = np.unique(background_ids, return_inverse=True, return_counts=True)
    sums = np.zeros((len(people), et.MAX_PROJECTIONS))
    squares = np.zeros(et.MAX_PROJECTIONS)
    rows = np.arange(len(background))
    for chunk in np.array_split(rows, max(1, len(rows) // 1000)):
        p = (transformer(background[chunk]) @ planes.T).astype(np.float64)
        indicator = np.zeros((len(chunk), len(people)))
        indicator[np.arange(len(chunk)), index[chunk]] = 1
        sums += indicator.T @ p
        squares += (p[counts[index[chunk]] >= 2] ** 2).sum(axis=0)
    repeated = counts >= 2
    within = squares - ((sums[repeated] ** 2) / counts[repeated, None]).sum(axis=0)
    pooled = np.sqrt(within / (counts[repeated].sum() - repeated.sum()))
    return mean[:, None, :], mean, confidence, pooled.astype(np.float32)


BOTH_UNDER = "kedua kesalahan sekecil mungkin"


def smaller_worse_error(results: dict, fold: int) -> tuple:
    """The setting whose worse error (owner rejected or other accepted) is smallest on `fold`."""
    return min(results, key=lambda c: max(1 - results[c][fold]["gen_ok"].mean(), results[c][fold]["imp_ok"].mean()))


def honest(results: dict, limit: float | None) -> tuple[dict, list]:
    """Choose on one half, report on the other. limit None = smallest worse error."""
    parts, chosen = [], []
    for k in (0, 1):
        config = smaller_worse_error(results, k) if limit is None else et.choose(results, k, limit)
        chosen.append(config)
        parts.append(results[config][1 - k])
    return et.merge(parts), chosen


def summary(r: dict) -> dict:
    _, _, _, eer, _ = ed.ber_roc(r["gen_ber"], r["imp_ber"])
    return {
        "frr_percent": round((1 - r["gen_ok"].mean()) * 100, 2),
        "far_percent": round(r["imp_ok"].mean() * 100, 4),
        "impostor_accepts": int(r["imp_ok"].sum()),
        "impostor_attempts": len(r["imp_ok"]),
        "genuine_ber_mean_percent": round(r["gen_ber"].mean() * 100, 2),
        "impostor_ber_mean_percent": round(r["imp_ber"].mean() * 100, 2),
        "ber_eer_percent": round(eer * 100, 2),
    }


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", type=Path, default=HERE / "results/lfw")
    parser.add_argument("--data", type=Path, default=HERE / "data/lfw/lfw")
    parser.add_argument("--model", type=Path, default=HERE.parent / "public/models/face_landmarker.task")
    parser.add_argument("--build-background", action="store_true")
    parser.add_argument("--features", nargs="+", choices=list(FEATURE_SETS), default=list(FEATURE_SETS))
    parser.add_argument("--transforms", nargs="+", default=["wccn", "lda-128", "lda-256"])
    parser.add_argument("--pca", nargs="+", type=int, default=[256, 512])
    parser.add_argument("--backgrounds", nargs="+", choices=["kecil", "besar"], default=["kecil", "besar"])
    parser.add_argument("--codes", nargs="+", choices=list(et.CODES), default=list(et.CODES))
    parser.add_argument("--enroll", type=int, default=5)
    parser.add_argument("--max-probes", type=int, default=10)
    parser.add_argument("--seed", type=int, default=0)
    parser.add_argument("--notes", type=Path)
    parser.add_argument("--copy-to", type=Path)
    parser.add_argument("--reuse", action="store_true")
    args = parser.parse_args()

    if args.build_background:
        build_background(args)
        return

    started = time.time()
    data = dict(np.load(args.out / "crops.npz", allow_pickle=False))
    extra = dict(np.load(args.out / "crops_latar.npz", allow_pickle=False))
    ids, extra_ids = data["identities"], extra["identities"]
    crops = data["crops"].astype(np.float32) / 255
    extra_crops = extra["crops"].astype(np.float32) / 255
    split = ed.split_protocol(ids, 6, args.enroll, args.max_probes, args.seed)
    names = list(split)
    folds = [{n: split[n] for n in names[0::2]}, {n: split[n] for n in names[1::2]}]
    print(f"{len(crops)} test crops, {len(extra_crops)} background crops of {len(set(extra_ids.tolist()))} people", flush=True)

    t = time.time()
    test_parts, extra_parts = compute_parts(crops), compute_parts(extra_crops)
    print(f"features in {time.time() - t:.0f}s: " + ", ".join(f"{k[0]}{'/cermin' if k[1] else ''} {v.shape[1]}" for k, v in test_parts.items()), flush=True)

    cache = args.out / "fitur_hasil.pkl"
    results: dict[tuple, list[dict]] = {}
    if cache.exists():
        with open(cache, "rb") as handle:  # written by this script
            results = pickle.load(handle)

    for feature_set in args.features if not args.reuse else []:
        test = assemble(test_parts, feature_set)
        extra_features = assemble(extra_parts, feature_set)
        for background_kind, transform, pca in itertools.product(args.backgrounds, args.transforms, args.pca):
            if transform.startswith("lda-") and int(transform.split("-")[1]) > pca:
                continue
            if all(len(results.get((feature_set, background_kind, transform, pca, c), [])) == 2 for c in args.codes):
                continue
            for c in args.codes:
                results.pop((feature_set, background_kind, transform, pca, c), None)
            t = time.time()
            for k, fold_set in enumerate(folds):
                outside = ~np.isin(ids, list(fold_set))
                background, background_ids = test[outside], ids[outside]
                if background_kind == "besar":
                    keep = ~np.isin(extra_ids, list(fold_set))
                    background = np.concatenate([background, extra_features[keep]])
                    background_ids = np.concatenate([background_ids, extra_ids[keep]])
                projections, mean, confidence, pooled = prepare(test, ids, background, background_ids, transform, pca)
                for code_name in args.codes:
                    config = (feature_set, background_kind, transform, pca, code_name)
                    results.setdefault(config, []).append(
                        et.evaluate_fold(projections, mean, confidence, pooled, fold_set, et.CODES[code_name], "own", args.enroll, args.seed + k))
            best = min((summary(et.merge(results[c])) for c in results if c[:4] == (feature_set, background_kind, transform, pca)),
                       key=lambda s: s["frr_percent"] + 1000 * (s["far_percent"] > 0.05))
            eer = summary(et.merge(results[(feature_set, background_kind, transform, pca, args.codes[0])]))["ber_eer_percent"]
            print(f"  {feature_set:<24} {background_kind:<5} {transform:<8} pca {pca:<4}: setara {eer:>5}%  "
                  f"terbaik dengan penyusup <= 0,05%: ditolak {best['frr_percent']}% penyusup {best['impostor_accepts']}  ({time.time() - t:.0f}s)", flush=True)
            with open(cache, "wb") as handle:
                pickle.dump(results, handle)

    rows = [{"features": c[0], "background": c[1], "transform": c[2], "pca": c[3], "code": c[4], **summary(et.merge(r))} for c, r in results.items()]
    with open(args.out / "fitur.csv", "w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0]))
        writer.writeheader()
        writer.writerows(rows)

    operating = []
    for label, limit in et.OPERATING_POINTS + [(BOTH_UNDER, None)]:
        merged, chosen = honest(results, limit)
        operating.append({"label": label, "limit": limit, **summary(merged), "chosen": chosen})
        print(f"{label:<32} ditolak {operating[-1]['frr_percent']}%  penyusup {operating[-1]['impostor_accepts']}/{operating[-1]['impostor_attempts']}", flush=True)

    # Same honest selection, but only among settings that keep the website features and a small background.
    baseline = {c: r for c, r in results.items() if c[0] == "website" and c[1] == "kecil"}
    baseline_points = [{"label": label, **summary(honest(baseline, limit)[0])} for label, limit in et.OPERATING_POINTS + [(BOTH_UNDER, None)]] if baseline else []

    figure = plot(args.out, results, operating, baseline_points)
    write_report(args, rows, operating, baseline_points, figure, time.time() - started)


def plot(out: Path, results: dict, operating: list[dict], baseline_points: list[dict]) -> str:
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    fig, ax = plt.subplots(figsize=(12, 5.5))
    colours = {f: plt.cm.tab10(i) for i, f in enumerate(FEATURE_SETS)}
    for config, r in results.items():
        s = summary(et.merge(r))
        ax.scatter(max(s["far_percent"], 1e-3), s["frr_percent"], s=10, color=colours[config[0]], alpha=0.35)
    for f in {c[0] for c in results}:
        ax.scatter([], [], color=colours[f], label=NAMES[f])
    if baseline_points:
        ax.plot([max(p["far_percent"], 1e-3) for p in baseline_points], [p["frr_percent"] for p in baseline_points], "o--", color="grey", label="titik kerja jujur sebelumnya (fitur website, latar kecil)")
    ax.plot([max(p["far_percent"], 1e-3) for p in operating], [p["frr_percent"] for p in operating], "o-", color="black", label="titik kerja jujur baru")
    ax.scatter([et.WEBSITE_NOW["far_percent"]], [et.WEBSITE_NOW["frr_percent"]], marker="s", s=80, color="red", label="website sekarang")
    ax.axhline(10, color="green", lw=0.8, ls=":")
    ax.set_xscale("log")
    ax.set_xlabel("orang lain diterima (%; skala log)")
    ax.set_ylabel("pemilik asli ditolak (%)")
    ax.set_title("Fitur lebih kaya + latar lebih besar (LFW)")
    ax.legend(fontsize=7, loc="upper left", bbox_to_anchor=(1.01, 1))
    fig.tight_layout()
    fig.savefig(out / "fitur_titik_kerja.png", dpi=130)
    plt.close(fig)
    return "fitur_titik_kerja.png"


def describe(config: tuple) -> str:
    f, background, transform, pca, code = config
    shape = "perataan dalam-orang" if transform == "wccn" else f"perataan dalam-orang + {transform.split('-')[1]} arah pembeda"
    return f"{NAMES[f]}; {NAMES[background]}; {shape} dari {pca} arah utama; {et.nice(code)}"


def write_report(args, rows, operating, baseline_points, figure, runtime) -> None:
    lines = [
        "# Percobaan fitur dan data latar (LFW)",
        "",
        f"Waktu jalan {runtime / 60:.0f} menit. Protokol sama dengan penyetelan sebelumnya: orang dengan minimal 6 foto, "
        f"{args.enroll} foto pendaftaran, maksimal {args.max_probes} foto login per orang, dibagi dua kelompok orang. "
        "Setelan dipilih di satu kelompok dan diuji di kelompok lain. Statistik tidak pernah memuat orang yang sedang diuji.",
        "",
        "## Titik kerja jujur",
        "",
        "| Titik kerja | Pemilik asli ditolak | Orang lain diterima | Sebelumnya: ditolak | Sebelumnya: orang lain diterima |",
        "|---|---:|---:|---:|---:|",
        f"| Website sekarang | {et.pct(et.WEBSITE_NOW['frr_percent'])} | {et.WEBSITE_NOW['impostor_accepts']} dari {et.WEBSITE_NOW['impostor_attempts']} | - | - |",
    ]
    for i, p in enumerate(operating):
        b = baseline_points[i] if baseline_points else None
        lines.append(f"| {p['label']} | {et.pct(p['frr_percent'])} | {p['impostor_accepts']} dari {p['impostor_attempts']} ({et.pct(p['far_percent'], 3)}) | "
                     + (f"{et.pct(b['frr_percent'])} | {b['impostor_accepts']} ({et.pct(b['far_percent'], 3)}) |" if b else "- | - |"))
    lines += ["", "Setelan yang terpilih:", ""]
    for p in operating:
        for k, c in enumerate(p["chosen"]):
            lines.append(f"- {p['label']}, dipilih di kelompok {k + 1}: {describe(c)}")
    lines += ["", f"![Titik kerja]({figure})", ""]
    if args.notes and args.notes.exists():
        lines += [args.notes.read_text(encoding="utf-8"), ""]

    lines += ["## Kesalahan setara per fitur (perataan dalam-orang, latar besar)", "",
              "| Fitur | Arah utama | Bit salah pemilik asli | Bit salah orang lain | Kesalahan setara |", "|---|---:|---:|---:|---:|"]
    for r in rows:
        if r["transform"] == "wccn" and r["background"] == "besar" and r["code"] == args.codes[0]:
            lines.append(f"| {NAMES[r['features']]} | {r['pca']} | {et.pct(r['genuine_ber_mean_percent'])} | {et.pct(r['impostor_ber_mean_percent'])} | {et.pct(r['ber_eer_percent'])} |")
    lines += ["", "Semua angka per setelan ada di `fitur.csv`.", ""]
    (args.out / "fitur_lfw.md").write_text("\n".join(lines), encoding="utf-8")
    print(f"wrote {args.out / 'fitur_lfw.md'}")
    if args.copy_to:
        args.copy_to.mkdir(parents=True, exist_ok=True)
        for name in ("fitur_lfw.md", "fitur.csv", figure):
            shutil.copy2(args.out / name, args.copy_to / name)
        print(f"copied to {args.copy_to}")


if __name__ == "__main__":
    main()
