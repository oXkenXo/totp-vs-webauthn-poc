"""Accuracy of the periocular pipeline on a public face dataset of still photos (e.g. LFW).

The live website averages many webcam frames; public datasets only have a few still photos per
person. This script reuses the website-matching code from periocular_crop.py (eye crop, quality
limits) and evaluate.py (fusion features, SimHash + repetition code, soft decoding), so the
numbers describe the same pipeline, only fed with photos instead of webcam frames.

Steps (each step caches its result, so later runs are fast):
1. (optional) --archive lfw.tgz: extract ONLY regular .jpg files, with tarfile's "data" filter.
2. Crop: MediaPipe Face Landmarker (IMAGE mode) on every photo of every identity with enough
   photos. Photos are skipped, and counted per reason, when there is not exactly one face, the
   eyes are too close together for a crop, or the website's quality limits fail (blink, head
   pose, brightness, light from one side). Crops are cached in <out>/crops.npz.
3. Protocol per identity with >= --min-photos usable photos (shuffled with a fixed seed):
   enroll from the first E photos (E in --enroll), probes are photos from index max(E) onward,
   so every enrollment size is tested on the same probes. One probe photo = one login attempt.
   Impostor attempts: every template against probes of other identities (capped, random).
4. Reports per setting (fusion weights x repetition x enrollment size): key-recovery FRR / FAR
   with soft decoding (as on the website), bit-error-rate (BER) distributions, EER/ROC when
   thresholding on BER, cosine-similarity EER. Writes CSV files, PNG plots and laporan_lfw.md.

Usage (from the repository root; -I keeps the dataset folder out of Python's import path):
    research/.venv/Scripts/python -I research/eval_dataset.py --archive research/data/lfw/lfw.tgz
    research/.venv/Scripts/python -I research/eval_dataset.py --data research/data/lfw/lfw --copy-to D:/projects/laporan-lfw

Never changes resources/js/periocular/config.js: it only recommends settings in the report.
"""

from __future__ import annotations

import argparse
import csv
import shutil
import sys
import tarfile
import time
from collections import Counter
from pathlib import Path

import cv2
import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))  # python -I does not add the script folder; the research folder is trusted.

import evaluate as ev  # noqa: E402
import periocular_crop as pc  # noqa: E402

WEBSITE_WEIGHTS = dict(ev.FUSION_WEIGHTS)
WEIGHT_GRID: dict[str, dict[str, float]] = {
    "website 0.5/0.2/0.3": WEBSITE_WEIGHTS,
    "lcn 1/0/0": {"lcn": 1.0, "clahe": 0.0, "lbp": 0.0},
    "clahe 0/1/0": {"lcn": 0.0, "clahe": 1.0, "lbp": 0.0},
    "lbp 0/0/1": {"lcn": 0.0, "clahe": 0.0, "lbp": 1.0},
    "rata 0.34/0.33/0.33": {"lcn": 0.34, "clahe": 0.33, "lbp": 0.33},
    "lcn+lbp 0.5/0/0.5": {"lcn": 0.5, "clahe": 0.0, "lbp": 0.5},
    "lbp-berat 0.3/0.2/0.5": {"lcn": 0.3, "clahe": 0.2, "lbp": 0.5},
}
WEBSITE_LABEL = "website 0.5/0.2/0.3"
CENTRED_SUFFIX = " +pusat"
IMAGE_SUFFIXES = {".jpg", ".jpeg", ".png"}


# ---------------------------------------------------------------- 1. archive

def extract_images(archive: Path, dest: Path) -> int:
    """Extract only regular image files from an untrusted tar archive (no links, devices, absolute paths)."""
    dest.mkdir(parents=True, exist_ok=True)
    count = refused = 0

    with tarfile.open(archive, "r:*") as tar:
        members = [m for m in tar.getmembers() if m.isreg() and Path(m.name).suffix.lower() in IMAGE_SUFFIXES]
        for member in members:
            try:
                tar.extract(member, dest, filter="data")
                count += 1
            except tarfile.FilterError as error:
                refused += 1
                print(f"  refused {member.name!r}: {error}")

    if refused:
        print(f"  {refused} unsafe archive entries were not extracted")
    return count


# ---------------------------------------------------------------- 2. crops

def create_image_landmarker(model_path: Path, max_faces: int):
    import mediapipe as mp

    if not model_path.exists():
        raise SystemExit(f"{model_path} not found. Download it from {pc.FACE_MODEL_URL}")

    options = mp.tasks.vision.FaceLandmarkerOptions(
        base_options=mp.tasks.BaseOptions(model_asset_path=str(model_path)),
        running_mode=mp.tasks.vision.RunningMode.IMAGE,
        num_faces=max_faces,
        output_face_blendshapes=True,
    )
    return mp.tasks.vision.FaceLandmarker.create_from_options(options)


def crop_photo(landmarker, image_bgr: np.ndarray, quality_gate: bool) -> tuple[np.ndarray | None, str]:
    """(crop, reason). Same checks as the website, except the ones that need a live video
    (motion, distance to the oval guide), which do not exist for a still photo."""
    import mediapipe as mp

    rgb = cv2.cvtColor(image_bgr, cv2.COLOR_BGR2RGB)
    result = landmarker.detect(mp.Image(image_format=mp.ImageFormat.SRGB, data=rgb))
    faces = len(result.face_landmarks)

    if faces == 0:
        return None, "tidak ada wajah"
    if faces > 1:
        return None, "lebih dari satu wajah"

    landmarks = result.face_landmarks[0]
    scores = {c.category_name: c.score for c in result.face_blendshapes[0]}
    blink = max(scores.get("eyeBlinkLeft", 0.0), scores.get("eyeBlinkRight", 0.0))
    yaw, pitch = pc.head_pose(landmarks, image_bgr.shape[1], image_bgr.shape[0])
    crop = pc.crop_periocular(image_bgr, landmarks)

    if crop is None:
        return None, "jarak mata < 60 px"
    if not quality_gate:
        return crop, "ok"

    detection = pc.Detection(1, landmarks, blink, yaw, pitch)
    centred = pc.Placement(eye_span=0.2, offset_x=0.0, offset_y=0.0, eye_center=(0.0, 0.0))
    problem = pc.quality_problem(detection, crop, centred, motion=0.0)
    reasons = {
        "eyes closed": "mata terpejam",
        "face the camera": "kepala menoleh/menunduk > 20 derajat",
        "too dark": "terlalu gelap",
        "too bright": "terlalu terang",
        "light from one side": "cahaya dari satu sisi",
    }
    return (None, reasons.get(problem, problem)) if problem else (crop, "ok")


def build_crops(args: argparse.Namespace, cache: Path) -> dict:
    """Crops of every identity with enough photos, plus why photos were dropped."""
    people = sorted(p for p in args.data.iterdir() if p.is_dir())
    photos = {p.name: sorted(f for f in p.iterdir() if f.suffix.lower() in IMAGE_SUFFIXES) for p in people}
    total_photos = sum(len(v) for v in photos.values())
    candidates = {k: v for k, v in photos.items() if len(v) >= args.min_photos}
    rng = np.random.default_rng(args.seed)
    drops: list[dict] = []

    for name, files in candidates.items():
        if args.max_photos and len(files) > args.max_photos:
            keep = set(rng.choice(len(files), args.max_photos, replace=False).tolist())
            for i, f in enumerate(files):
                if i not in keep:
                    drops.append({"identity": name, "file": f.name, "reason": f"subsampel (maks {args.max_photos} foto/orang)"})
            candidates[name] = [f for i, f in enumerate(files) if i in keep]

    landmarker = create_image_landmarker(args.model, max_faces=2)
    crops, identities, files_out = [], [], []
    started, done = time.time(), 0
    todo = sum(len(v) for v in candidates.values())

    for name, files in candidates.items():
        for f in files:
            image = cv2.imread(str(f), cv2.IMREAD_COLOR)
            done += 1

            if image is None:
                drops.append({"identity": name, "file": f.name, "reason": "tidak bisa dibaca"})
                continue
            if args.upscale != 1:
                image = cv2.resize(image, None, fx=args.upscale, fy=args.upscale, interpolation=cv2.INTER_CUBIC)

            crop, reason = crop_photo(landmarker, image, not args.no_quality_gate)

            if crop is None:
                drops.append({"identity": name, "file": f.name, "reason": reason})
            else:
                crops.append(np.round(crop * 255).astype(np.uint8))
                identities.append(name)
                files_out.append(f.name)

            if done % 500 == 0:
                print(f"  cropped {done}/{todo} photos ({time.time() - started:.0f}s)", flush=True)

    landmarker.close()
    np.savez_compressed(
        cache,
        crops=np.stack(crops),
        identities=np.array(identities),
        files=np.array(files_out),
        drop_identity=np.array([d["identity"] for d in drops]),
        drop_file=np.array([d["file"] for d in drops]),
        drop_reason=np.array([d["reason"] for d in drops]),
        total_photos=total_photos,
        total_identities=len(photos),
        candidate_identities=len(candidates),
        upscale=args.upscale,
    )
    print(f"  {len(crops)} usable crops, {len(drops)} photos dropped, {time.time() - started:.0f}s")
    return dict(np.load(cache, allow_pickle=False))


# ---------------------------------------------------------------- 3. protocol

def split_protocol(identities: np.ndarray, min_photos: int, max_enroll: int, max_probes: int, seed: int) -> dict[str, dict]:
    """Per identity: shuffled indices of usable crops; [0:E] enroll, [max_enroll:] probes."""
    rng = np.random.default_rng(seed)
    split = {}

    for name in sorted(set(identities.tolist())):
        idx = np.flatnonzero(identities == name)
        if len(idx) < min_photos:
            continue
        idx = rng.permutation(idx)
        split[name] = {"order": idx, "probes": idx[max_enroll:][:max_probes] if max_probes else idx[max_enroll:]}

    return split


def soft_reproduce_single(projections: np.ndarray, template: dict, secret: np.ndarray, repetition: int) -> tuple[np.ndarray, np.ndarray]:
    """FuzzyExtractor.reproduce(soft=True) for many one-frame logins at once.

    With one frame the std over frames is 0, so the confidence is |projection| / 1e-6: the same
    weighting the website would apply. Returns (unlocked per probe, bit errors per probe)."""
    selected = projections[:, template["indices"]]
    noisy = (template["commitment"][None, :] ^ (selected > 0)).reshape(len(selected), ev.SECRET_BITS, repetition)
    confidence = (np.abs(selected) / 1e-6).reshape(noisy.shape)
    decoded = ((np.where(noisy == 1, 1.0, -1.0) * confidence).sum(axis=2) > 0).astype(int)
    unlocked = (decoded == secret[None, :]).all(axis=1)
    errors = (noisy != secret[None, :, None]).sum(axis=(1, 2))
    return unlocked, errors


def evaluate_setting(features: np.ndarray, split: dict, enroll_count: int, repetition: int, impostor_cap: int, seed: int, check: bool, projections: np.ndarray | None = None) -> dict:
    """Key recovery for one (features, repetition, enrollment size). Returns per-attempt arrays.

    The hyperplanes only depend on the feature dimension (fixed seed), so callers may pass the
    projections of `features` once for every repetition and enrollment size."""
    extractor = ev.FuzzyExtractor(features.shape[1], repetition)
    if projections is None:
        projections = features @ extractor.planes.T
    rng = np.random.default_rng(seed)
    pick = np.random.default_rng(seed + 1)
    names = list(split)
    probe_owner = np.concatenate([[i] * len(split[n]["probes"]) for i, n in enumerate(names)])
    probe_index = np.concatenate([split[n]["probes"] for n in names])
    unit = features / np.linalg.norm(features, axis=1, keepdims=True)
    out = {k: [] for k in ("gen_ok", "gen_err", "gen_cos", "gen_id", "imp_ok", "imp_err", "imp_cos", "imp_id")}

    for i, name in enumerate(names):
        enroll_idx = split[name]["order"][:enroll_count]
        helper = extractor.enroll(features[enroll_idx], rng)
        mean = features[enroll_idx].mean(axis=0)
        mean = mean / np.linalg.norm(mean)

        genuine = split[name]["probes"]
        ok, err = soft_reproduce_single(projections[genuine], helper, helper["secret"], repetition)
        out["gen_ok"].append(ok)
        out["gen_err"].append(err)
        out["gen_cos"].append(unit[genuine] @ mean)
        out["gen_id"].append(np.full(len(genuine), i))

        others = probe_index[probe_owner != i]
        if impostor_cap and len(others) > impostor_cap:
            others = pick.choice(others, impostor_cap, replace=False)
        ok_i, err_i = soft_reproduce_single(projections[others], helper, helper["secret"], repetition)
        out["imp_ok"].append(ok_i)
        out["imp_err"].append(err_i)
        out["imp_cos"].append(unit[others] @ mean)
        out["imp_id"].append(np.full(len(others), i))

        if check and i < 3:
            # The vectorised decoder must give exactly what evaluate.py (the website port) gives.
            for j in list(genuine[:2]) + list(others[:2]):
                same_ok, same_err = extractor.reproduce(features[j : j + 1], helper, soft=True)
                v_ok, v_err = soft_reproduce_single(projections[j : j + 1], helper, helper["secret"], repetition)
                assert same_ok == bool(v_ok[0]) and same_err == int(v_err[0]), "vectorised decoder differs from evaluate.py"

    result = {k: np.concatenate(v) for k, v in out.items()}
    result["code_length"] = extractor.code_length
    return result


# ---------------------------------------------------------------- 4. metrics

def evaluate_centered(features: np.ndarray, identities: np.ndarray, split: dict, enroll_count: int, repetition: int, impostor_cap: int, seed: int, cache: dict) -> dict:
    """Experiment (not on the website): subtract a population-mean feature before SimHash.

    Eye crops of different people share a large common component, so SimHash bits of different
    people agree far more often than 50%. The website would ship the mean as a fixed constant.
    To keep the mean free of the tested people, identities are split into two folds: each fold is
    evaluated (enrollment, genuine and impostor probes all from that fold) with the mean of every
    usable crop that does NOT belong to that fold."""
    names = list(split)
    parts = []

    for k, fold in enumerate((names[0::2], names[1::2])):
        if k not in cache:  # same for every repetition and enrollment size of one feature setting
            background = ~np.isin(identities, fold)
            centred = features - features[background].mean(axis=0)
            centred /= np.linalg.norm(centred, axis=1, keepdims=True)
            cache[k] = (centred, centred @ ev.FuzzyExtractor(features.shape[1], repetition).planes.T)
        centred, projections = cache[k]
        r = evaluate_setting(centred, {n: split[n] for n in fold}, enroll_count, repetition, impostor_cap, seed + k, check=False, projections=projections)
        to_global = np.array([names.index(n) for n in fold])
        r["gen_id"], r["imp_id"] = to_global[r["gen_id"]], to_global[r["imp_id"]]
        parts.append(r)

    merged = {key: np.concatenate([p[key] for p in parts]) for key in parts[0] if key != "code_length"}
    merged["code_length"] = parts[0]["code_length"]
    return merged


def ber_roc(genuine_ber: np.ndarray, impostor_ber: np.ndarray) -> tuple[np.ndarray, np.ndarray, np.ndarray, float, float]:
    """Accept when BER <= t. Returns thresholds, FRR(t), FAR(t), EER, threshold at EER."""
    thresholds = np.unique(np.concatenate([genuine_ber, impostor_ber, [0.0, 1.0]]))
    g, i = np.sort(genuine_ber), np.sort(impostor_ber)
    frr = 1 - np.searchsorted(g, thresholds, side="right") / len(g)
    far = np.searchsorted(i, thresholds, side="right") / len(i)
    best = int(np.argmin(np.abs(frr - far)))
    return thresholds, frr, far, float((frr[best] + far[best]) / 2), float(thresholds[best])


def far_upper_bound(accepts: int, attempts: int) -> float:
    """95% upper bound on FAR; with 0 accepts this is the rule of three (3 / n)."""
    if attempts == 0:
        return float("nan")
    if accepts == 0:
        return 3 / attempts
    p = accepts / attempts
    return p + 1.96 * np.sqrt(p * (1 - p) / attempts)


def summarize(label: str, enroll_count: int, repetition: int, r: dict) -> dict:
    gen_ber = r["gen_err"] / r["code_length"]
    imp_ber = r["imp_err"] / r["code_length"]
    _, _, _, ber_eer, ber_thr = ber_roc(gen_ber, imp_ber)
    cos_eer, cos_thr = ev.eer(r["gen_cos"], r["imp_cos"])
    imp_accepts = int(r["imp_ok"].sum())
    return {
        "weights": label,
        "enroll_photos": enroll_count,
        "repetition": repetition,
        "frr_percent": round((1 - r["gen_ok"].mean()) * 100, 2),
        "far_percent": round(r["imp_ok"].mean() * 100, 4),
        "far_upper95_percent": round(far_upper_bound(imp_accepts, len(r["imp_ok"])) * 100, 4),
        "impostor_accepts": imp_accepts,
        "genuine_attempts": len(r["gen_ok"]),
        "impostor_attempts": len(r["imp_ok"]),
        "genuine_ber_mean_percent": round(gen_ber.mean() * 100, 2),
        "genuine_ber_p90_percent": round(np.percentile(gen_ber, 90) * 100, 2),
        "impostor_ber_mean_percent": round(imp_ber.mean() * 100, 2),
        "impostor_ber_p1_percent": round(np.percentile(imp_ber, 1) * 100, 2),
        "ber_eer_percent": round(ber_eer * 100, 2),
        "ber_eer_threshold_percent": round(ber_thr * 100, 2),
        "cosine_eer_percent": round(cos_eer * 100, 2),
    }


def write_csv(path: Path, rows: list[dict]) -> None:
    if not rows:
        return
    with open(path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0]))
        writer.writeheader()
        writer.writerows(rows)


# ---------------------------------------------------------------- plots

def plot_all(out: Path, website: dict[int, dict], website_centred: dict[int, dict], grid_rows: list[dict], crops: np.ndarray, repetitions: list[int]) -> list[str]:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    names = []

    panels = [(f"Setelan website, daftar {e} foto", r) for e, r in sorted(website.items())]
    panels += [(f"Website + pemusatan, daftar {e} foto", r) for e, r in sorted(website_centred.items())]
    columns = max(1, len(website))
    fig, axes = plt.subplots((len(panels) + columns - 1) // columns, columns, figsize=(6 * columns, 4 * ((len(panels) + columns - 1) // columns)), squeeze=False)
    for ax, (title, r) in zip(axes.ravel(), panels):
        gen, imp = r["gen_err"] / r["code_length"] * 100, r["imp_err"] / r["code_length"] * 100
        bins = np.linspace(0, 70, 71)
        ax.hist(imp, bins=bins, density=True, alpha=0.6, label=f"impostor (n={len(imp)})", color="#c0504d")
        ax.hist(gen, bins=bins, density=True, alpha=0.6, label=f"genuine (n={len(gen)})", color="#4f81bd")
        ax.axvline(50, ls=":", color="grey", lw=0.8)
        ax.set_xlabel("bit error rate (%)")
        ax.set_ylabel("kepadatan")
        ax.set_title(f"{title}, repetisi 5")
        ax.legend()
    fig.tight_layout()
    fig.savefig(out / "ber_distribution.png", dpi=150)
    plt.close(fig)
    names.append("ber_distribution.png")

    fig, ax = plt.subplots(figsize=(6, 5))
    curves = [(f"daftar {e} foto", "-", r) for e, r in sorted(website.items())]
    curves += [(f"daftar {e} foto + pemusatan", "--", r) for e, r in sorted(website_centred.items())]
    for label, style, r in curves:
        _, frr, far, eer_rate, _ = ber_roc(r["gen_err"] / r["code_length"], r["imp_err"] / r["code_length"])
        line = ax.plot(np.maximum(far, 1e-5) * 100, (1 - frr) * 100, ls=style, label=f"{label} (EER {eer_rate * 100:.1f}%)")[0]
        point_far = max(r["imp_ok"].mean(), 1e-5) * 100
        ax.scatter([point_far], [r["gen_ok"].mean() * 100], marker="x", s=60, zorder=3, color=line.get_color())
    ax.plot([1e-3, 100], [1e-3, 100], ls=":", color="grey", lw=0.8)
    ax.set_xscale("log")
    ax.set_xlim(1e-3, 100)
    ax.set_ylim(0, 100)
    ax.set_xlabel("FAR (%) - skala log")
    ax.set_ylabel("1 - FRR (%)")
    ax.set_title("ROC dengan ambang bit error rate (setelan website)\nx = titik kerja dekoder (pemulihan kunci)")
    ax.legend(loc="lower right")
    fig.tight_layout()
    fig.savefig(out / "roc_ber.png", dpi=150)
    plt.close(fig)
    names.append("roc_ber.png")

    labels = list(dict.fromkeys(r["weights"] for r in grid_rows))
    enrolls = sorted({r["enroll_photos"] for r in grid_rows})
    fig, axes = plt.subplots(1, len(enrolls), figsize=(6 * len(enrolls), 0.5 * len(labels) + 2), squeeze=False)
    for ax, enroll_count in zip(axes[0], enrolls):
        table = np.full((len(labels), len(repetitions)), np.nan)
        accepts = np.zeros(table.shape, dtype=int)
        for r in grid_rows:
            if r["enroll_photos"] == enroll_count:
                cell = labels.index(r["weights"]), repetitions.index(r["repetition"])
                table[cell] = r["frr_percent"]
                accepts[cell] = r["impostor_accepts"]
        im = ax.imshow(table, cmap="viridis_r", aspect="auto", vmin=0, vmax=100)
        for (y, x), value in np.ndenumerate(table):
            text = f"{value:.1f}" + (f"\n{accepts[y, x]} lolos" if accepts[y, x] else "")
            ax.text(x, y, text, ha="center", va="center", color="white" if value > 50 else "black", fontsize=8)
        ax.set_xticks(range(len(repetitions)), [f"rep {r}" for r in repetitions])
        ax.set_yticks(range(len(labels)), labels)
        ax.set_title(f"FRR (%), daftar {enroll_count} foto (n lolos = penyusup berhasil)")
        fig.colorbar(im, ax=ax)
    fig.tight_layout()
    fig.savefig(out / "grid_frr.png", dpi=150)
    plt.close(fig)
    names.append("grid_frr.png")

    sample = crops[np.linspace(0, len(crops) - 1, min(24, len(crops))).astype(int)]
    rows = [np.hstack(list(sample[i : i + 6])) for i in range(0, len(sample) - len(sample) % 6, 6)]
    if rows:
        cv2.imwrite(str(out / "contoh_crop.png"), cv2.resize(np.vstack(rows), None, fx=2, fy=2, interpolation=cv2.INTER_NEAREST))
        names.append("contoh_crop.png")

    return names


# ---------------------------------------------------------------- report

def pct(value: float, digits: int = 2) -> str:
    return f"{value:.{digits}f}".replace(".", ",") + "%"


USABLE_FRR_PERCENT = 50  # a setting that rejects more genuine logins than this is not a usable login method


def decoder_bands(website: dict[int, dict]) -> list[dict]:
    """Unlock rate per 5%-band of bit error rate: how much noise the repetition code can absorb."""
    rows = []
    for enroll_count, r in sorted(website.items()):
        for kind in ("gen", "imp"):
            ber = r[f"{kind}_err"] / r["code_length"] * 100
            for low in range(0, 50, 5):
                inside = (ber >= low) & (ber < low + 5)
                if inside.any():
                    rows.append({
                        "enroll_photos": enroll_count, "kind": "genuine" if kind == "gen" else "impostor",
                        "ber_band": f"{low}-{low + 5}%", "attempts": int(inside.sum()),
                        "unlock_percent": round(float(r[f"{kind}_ok"][inside].mean()) * 100, 1),
                    })
    return rows


def write_report(out: Path, args: argparse.Namespace, data: dict, split: dict, grid_rows: list[dict], website_rows: list[dict], best: dict | None, runtime: float, bands: list[dict]) -> None:
    reasons = Counter(data["drop_reason"].tolist())
    usable = len(data["crops"])
    ids_usable = len(set(data["identities"].tolist()))
    probes = sum(len(v["probes"]) for v in split.values())
    lines = [
        "# Evaluasi periokular pada dataset LFW",
        "",
        f"Dibuat otomatis oleh `research/eval_dataset.py` ({time.strftime('%Y-%m-%d %H:%M')}, waktu jalan {runtime / 60:.1f} menit).",
        "",
        "## Ringkasan",
        "",
    ]

    for row in website_rows:
        lines.append(
            f"- **{'Setelan website + pemusatan (eksperimen)' if row['weights'].endswith(CENTRED_SUFFIX) else 'Setelan website'}** (bobot LCN 0,5 / CLAHE 0,2 / LBP 0,3, repetisi 5, soft decoding), daftar dari "
            f"**{row['enroll_photos']} foto**: FRR **{pct(row['frr_percent'])}**, FAR **{pct(row['far_percent'], 4)}** "
            f"({row['impostor_accepts']} dari {row['impostor_attempts']} percobaan penyusup; batas atas 95% {pct(row['far_upper95_percent'], 4)}). "
            f"EER bit error rate {pct(row['ber_eer_percent'])}, EER kemiripan kosinus {pct(row['cosine_eer_percent'])}."
        )
    separating = min(grid_rows, key=lambda r: r["ber_eer_percent"])
    if best:
        verdict = "" if best["frr_percent"] <= USABLE_FRR_PERCENT else f" FRR di atas {USABLE_FRR_PERCENT}%, jadi **tidak ada setelan di grid yang layak** untuk login pada data ini."
        lines.append(
            f"- FRR terendah dengan FAR teramati 0%: bobot `{best['weights']}`, repetisi "
            f"{best['repetition']}, daftar {best['enroll_photos']} foto: FRR {pct(best['frr_percent'])}, FAR {pct(best['far_percent'], 4)} "
            f"(batas atas 95% {pct(best['far_upper95_percent'], 4)}).{verdict}"
        )
    lines.append(
        f"- Pemisahan asli vs penyusup terbaik (EER bit error rate terendah): bobot `{separating['weights']}`, repetisi "
        f"{separating['repetition']}, daftar {separating['enroll_photos']} foto: EER {pct(separating['ber_eer_percent'])}."
    )
    if args.notes:
        lines += ["", args.notes.read_text(encoding="utf-8").strip()]
    lines += [
        "",
        "## Data dan protokol",
        "",
        f"- Dataset: LFW (Labeled Faces in the Wild), {int(data['total_photos'])} foto dari {int(data['total_identities'])} orang.",
        f"- Kandidat: orang dengan minimal {args.min_photos} foto ({int(data['candidate_identities'])} orang), "
        f"maksimal {args.max_photos} foto per orang (diambil acak, seed {args.seed}) agar beberapa orang dengan ratusan foto tidak mendominasi.",
        f"- Foto diperbesar {data['upscale']}x (bikubik) sebelum deteksi: foto LFW berukuran 250x250 sehingga jarak sudut luar mata "
        "sering di bawah batas 60 px website. Potongan mata tetap 96x48 seperti website, jadi detailnya tidak bertambah.",
        f"- Foto terpakai: **{usable}** dari {usable + len(data['drop_reason'])} foto kandidat, dari {ids_usable} orang. "
        f"Orang dengan minimal {args.min_photos} foto terpakai: **{len(split)}**.",
        "",
        "Foto yang dibuang dan alasannya:",
        "",
        "| Alasan | Jumlah foto |",
        "|---|---:|",
    ]
    lines += [f"| {reason} | {count} |" for reason, count in reasons.most_common()]
    lines += [
        "",
        f"- Pendaftaran: {' dan '.join(str(e) for e in args.enroll)} foto pertama per orang (website memakai 40 frame webcam).",
        f"- Percobaan login asli (genuine): foto ke-{max(args.enroll) + 1} dan seterusnya, maksimal {args.max_probes} per orang, "
        f"sama untuk semua ukuran pendaftaran: **{probes}** percobaan. Satu foto = satu login (website memakai 15 frame).",
        f"- Percobaan penyusup (impostor): setiap template dicoba dengan maksimal {args.impostor_cap} foto login acak milik orang lain.",
        "- Fitur, SimHash 2048 proyeksi, rahasia 128 bit, kode repetisi dan soft decoding memakai fungsi yang sama dengan "
        "`research/evaluate.py` (port dari website). Dekoder vektor yang dipakai di sini dicek sama persis dengan `FuzzyExtractor.reproduce`.",
        "- Dengan satu foto per login, simpangan baku antar frame = 0, sehingga bobot soft decoding menjadi |proyeksi| saja.",
        "- **Pemusatan (eksperimen, belum ada di website)**, ditandai `+pusat`: vektor fitur dikurangi rata-rata fitur populasi "
        "sebelum SimHash, lalu dinormalkan lagi. Agar rata-rata itu tidak memuat orang yang diuji, orang dibagi dua kelompok: "
        "tiap kelompok diuji (daftar, login asli dan penyusup dari kelompok itu sendiri) memakai rata-rata dari semua foto di luar "
        "kelompok itu. Karena itu jumlah percobaan penyusupnya lebih sedikit daripada tanpa pemusatan.",
        "",
        "## Hasil setelan website",
        "",
        "| Setelan | Daftar | Repetisi | FRR | FAR | Batas atas FAR 95% | BER asli rata-rata | BER penyusup rata-rata | BER penyusup persentil 1 | EER BER | EER kosinus |",
        "|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|",
    ]
    for r in [r for r in grid_rows if r["weights"] in (WEBSITE_LABEL, WEBSITE_LABEL + CENTRED_SUFFIX)]:
        lines.append(
            f"| {r['weights']} | {r['enroll_photos']} | {r['repetition']} | {pct(r['frr_percent'])} | {pct(r['far_percent'], 4)} | {pct(r['far_upper95_percent'], 4)} | "
            f"{pct(r['genuine_ber_mean_percent'])} | {pct(r['impostor_ber_mean_percent'])} | {pct(r['impostor_ber_p1_percent'])} | "
            f"{pct(r['ber_eer_percent'])} | {pct(r['cosine_eer_percent'])} |"
        )
    lines += [
        "",
        "![Distribusi bit error rate](ber_distribution.png)",
        "",
        "![ROC](roc_ber.png)",
        "",
        "Cara membaca: kunci hanya pulih bila bit error rate login cukup rendah agar kode repetisi bisa memperbaikinya. "
        "Kalau distribusi asli (biru) dan penyusup (merah) saling tumpang tindih, tidak ada ambang yang bisa memisahkan keduanya; "
        "EER BER adalah titik di mana FRR = FAR bila ambang itu dipilih bebas. Titik x di grafik ROC adalah titik kerja dekoder "
        "yang sebenarnya dipakai website.",
        "",
        "Seberapa banyak derau yang bisa diperbaiki dekoder (setelan website, repetisi 5): persentase percobaan yang membuka kunci "
        "per rentang bit error rate. Ini sifat kode repetisi + soft decoding, bukan sifat dataset, jadi berlaku juga untuk webcam.",
        "",
        "| Daftar | Jenis | BER | Percobaan | Kunci terbuka |",
        "|---:|---|---|---:|---:|",
        *[f"| {b['enroll_photos']} | {b['kind']} | {b['ber_band']} | {b['attempts']} | {pct(b['unlock_percent'], 1)} |" for b in bands],
        "",
        "## Kalibrasi (grid search)",
        "",
        "Semua kombinasi bobot fitur x repetisi x jumlah foto pendaftaran, diurutkan dari FRR terendah di antara yang FAR-nya 0%:",
        "",
        "| Bobot (LCN/CLAHE/LBP) | Daftar | Repetisi | FRR | FAR | Batas atas FAR 95% | EER BER | EER kosinus |",
        "|---|---:|---:|---:|---:|---:|---:|---:|",
    ]
    ordered = sorted(grid_rows, key=lambda r: (r["impostor_accepts"] > 0, r["frr_percent"], r["ber_eer_percent"]))
    for r in ordered:
        lines.append(
            f"| {r['weights']} | {r['enroll_photos']} | {r['repetition']} | {pct(r['frr_percent'])} | {pct(r['far_percent'], 4)} | "
            f"{pct(r['far_upper95_percent'], 4)} | {pct(r['ber_eer_percent'])} | {pct(r['cosine_eer_percent'])} |"
        )
    lines += [
        "",
        "![FRR per setelan](grid_frr.png)",
        "",
        "## Rekomendasi",
        "",
        "Rekomendasi otomatis (lihat juga bagian interpretasi di atas, bila ada):",
        "",
    ]
    if best and best["frr_percent"] > USABLE_FRR_PERCENT:
        lines.append(
            f"- Tidak ada setelan dengan FAR 0% dan FRR di bawah {USABLE_FRR_PERCENT}%; jangan ubah `fuzzyExtractor.repetition` atau "
            f"`features.fusion` di `resources/js/periocular/config.js` hanya berdasarkan data ini. Pemisahan terbaik: `{separating['weights']}`."
        )
    elif best:
        lines.append(
            f"- Kandidat setelan: bobot `{best['weights']}`, repetisi {best['repetition']}. Kalau ini berbeda dari website, "
            "ubah `features.fusion` dan/atau `fuzzyExtractor.repetition` di `resources/js/periocular/config.js` **hanya setelah** "
            "diuji ulang dengan data webcam asli (`research/record.py` + `research/evaluate.py`). Skrip ini tidak mengubah config."
        )
    else:
        lines.append("- Tidak ada setelan dengan FAR teramati 0%; jangan ubah config berdasarkan data ini.")
    lines += [
        "",
        "## Keterbatasan (harus disebut di laporan)",
        "",
        "- **Foto diam, bukan frame webcam langsung.** Website merata-ratakan 40 frame saat daftar dan 15 frame saat login; di sini "
        "hanya 3-5 foto saat daftar dan 1 foto saat login. Rata-rata frame menekan derau, jadi FRR di sini **pesimistis** (lebih buruk) "
        "dibanding pemakaian nyata, sementara FAR tidak bisa dibandingkan langsung.",
        "- **Variasi LFW jauh lebih besar** daripada login sehari-hari: foto berita dari tahun berbeda, pose, ekspresi, kacamata, "
        "pencahayaan, kompresi JPEG dan resolusi mata yang rendah (sekitar batas minimum website).",
        "- **Sedikit foto per orang**: bit paling stabil dipilih dari 3-5 foto saja, sehingga perkiraan stabilitas kasar.",
        "- **FAR 0% bukan berarti aman**: dengan n percobaan tanpa satu pun lolos, batas atas 95% FAR adalah sekitar 3/n.",
        "- **Liveness tidak diuji**: tidak ada uji serangan foto/layar/topeng.",
        "- **Sampel subset**: hanya sebagian orang dan foto LFW (lihat Data dan protokol), dan percobaan penyusup dibatasi.",
        "- **LFW hanya untuk riset**: wajah tokoh publik tanpa persetujuan biometrik; jangan dipakai untuk produk dan jangan "
        "menampilkan foto/potongan mata di publikasi tanpa memeriksa ketentuan dataset.",
        "",
        "## Berkas",
        "",
        "- `grid.csv`: semua setelan grid. `website_attempts.csv`: setiap percobaan setelan website. `per_identity.csv`: per orang. "
        "`dropped_photos.csv`: foto yang dibuang dan alasannya.",
        "- `ber_distribution.png`, `roc_ber.png`, `grid_frr.png`, `contoh_crop.png`.",
        "",
        "Menjalankan ulang (dari root repo):",
        "",
        "```",
        "research/.venv/Scripts/python -I research/eval_dataset.py --data research/data/lfw/lfw",
        "```",
        "",
    ]
    (out / "laporan_lfw.md").write_text("\n".join(lines), encoding="utf-8")


# ---------------------------------------------------------------- main

def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--archive", type=Path, help="lfw.tgz to extract (images only) into its own folder, then exit")
    parser.add_argument("--data", type=Path, default=HERE / "data/lfw/lfw", help="folder with one sub-folder of photos per person")
    parser.add_argument("--out", type=Path, default=HERE / "results/lfw")
    parser.add_argument("--model", type=Path, default=HERE.parent / "public/models/face_landmarker.task")
    parser.add_argument("--min-photos", type=int, default=6, help="usable photos needed per identity")
    parser.add_argument("--max-photos", type=int, default=20, help="random photos per identity before cropping (0 = all)")
    parser.add_argument("--max-probes", type=int, default=10, help="genuine login photos per identity (0 = all)")
    parser.add_argument("--impostor-cap", type=int, default=1000, help="impostor photos tried against each template (0 = all)")
    parser.add_argument("--enroll", type=int, nargs="+", default=[3, 5])
    parser.add_argument("--repetition", type=int, nargs="+", default=[5, 7, 9])
    parser.add_argument("--weights", nargs="+", choices=list(WEIGHT_GRID), default=list(WEIGHT_GRID))
    parser.add_argument("--upscale", type=float, default=2.0, help="resize photos before detection (LFW is 250x250)")
    parser.add_argument("--no-quality-gate", action="store_true", help="keep photos that fail the website's quality limits")
    parser.add_argument("--recrop", action="store_true", help="ignore the cached crops")
    parser.add_argument("--center", choices=["no", "yes", "both"], default="both", help="also test subtracting a population-mean feature (experiment)")
    parser.add_argument("--seed", type=int, default=0)
    parser.add_argument("--copy-to", type=Path, help="also copy laporan_lfw.md and the plots here")
    parser.add_argument("--notes", type=Path, help="hand-written markdown (interpretation) inserted after the summary of the report")
    args = parser.parse_args()

    if args.archive:
        dest = args.archive.parent
        print(f"extracted {extract_images(args.archive, dest)} images into {dest}")
        return

    if args.min_photos <= max(args.enroll):
        raise SystemExit("--min-photos must be larger than the largest --enroll, so every identity has a probe.")
    if WEBSITE_LABEL not in args.weights:
        args.weights.insert(0, WEBSITE_LABEL)

    started = time.time()
    args.out.mkdir(parents=True, exist_ok=True)
    cache = args.out / "crops.npz"

    if cache.exists() and not args.recrop:
        print(f"using cached crops {cache}")
        data = dict(np.load(cache, allow_pickle=False))
    else:
        print(f"cropping photos in {args.data} ...")
        data = build_crops(args, cache)

    write_csv(args.out / "dropped_photos.csv", [
        {"identity": i, "file": f, "reason": r} for i, f, r in zip(data["drop_identity"], data["drop_file"], data["drop_reason"])
    ])
    print("dropped:", dict(Counter(data["drop_reason"].tolist()).most_common()))

    split = split_protocol(data["identities"], args.min_photos, max(args.enroll), args.max_probes, args.seed)
    print(f"{len(split)} identities with >= {args.min_photos} usable photos")
    if len(split) < 2:
        raise SystemExit("Not enough identities.")

    crops = data["crops"].astype(np.float32) / 255
    grid_rows: list[dict] = []
    website: dict[int, dict] = {}
    website_centred: dict[int, dict] = {}
    centre_modes = {"no": [False], "yes": [True], "both": [False, True]}[args.center]

    for label in args.weights:
        t = time.time()
        extract = ev.fusion_extractor(WEIGHT_GRID[label])
        features = np.stack([extract(c) for c in crops])
        projections = features @ ev.FuzzyExtractor(features.shape[1], ev.WEBSITE_REPETITION).planes.T
        centred_cache: dict = {}
        print(f"\n[{label}] features {features.shape} in {time.time() - t:.0f}s")

        for repetition in args.repetition:
            if ev.SECRET_BITS * repetition > ev.PROJECTION_COUNT:
                print(f"  skip repetition {repetition}: needs more than {ev.PROJECTION_COUNT} projections")
                continue
            for enroll_count in args.enroll:
                for centred in centre_modes:
                    if centred:
                        r = evaluate_centered(features, data["identities"], split, enroll_count, repetition, args.impostor_cap, args.seed, centred_cache)
                    else:
                        r = evaluate_setting(features, split, enroll_count, repetition, args.impostor_cap, args.seed, check=not grid_rows, projections=projections)
                    row = summarize(label + CENTRED_SUFFIX if centred else label, enroll_count, repetition, r)
                    grid_rows.append(row)
                    print(
                        f"  rep {repetition} enroll {enroll_count}{' centred' if centred else ''}: FRR {row['frr_percent']}%  FAR {row['far_percent']}% "
                        f"({row['impostor_accepts']}/{row['impostor_attempts']})  BER gen {row['genuine_ber_mean_percent']}% "
                        f"imp {row['impostor_ber_mean_percent']}%  BER-EER {row['ber_eer_percent']}%  cos-EER {row['cosine_eer_percent']}%",
                        flush=True,
                    )
                    if label == WEBSITE_LABEL and repetition == ev.WEBSITE_REPETITION:
                        (website_centred if centred else website)[enroll_count] = r

        write_csv(args.out / "grid.csv", grid_rows)

    names = list(split)
    attempts, per_identity = [], []
    for enroll_count, r in sorted(website.items()):
        for kind in ("gen", "imp"):
            for owner, ok, err, cos in zip(r[f"{kind}_id"], r[f"{kind}_ok"], r[f"{kind}_err"], r[f"{kind}_cos"]):
                attempts.append({
                    "enroll_photos": enroll_count, "account": names[owner], "kind": "genuine" if kind == "gen" else "impostor",
                    "unlocked": int(ok), "bit_errors": int(err), "ber_percent": round(err / r["code_length"] * 100, 3), "cosine": round(float(cos), 4),
                })
        for i, name in enumerate(names):
            g, m = r["gen_id"] == i, r["imp_id"] == i
            per_identity.append({
                "enroll_photos": enroll_count, "account": name, "usable_photos": len(split[name]["order"]),
                "genuine_attempts": int(g.sum()), "frr_percent": round((1 - r["gen_ok"][g].mean()) * 100, 2),
                "genuine_ber_mean_percent": round(r["gen_err"][g].mean() / r["code_length"] * 100, 2),
                "impostor_attempts": int(m.sum()), "impostor_accepts": int(r["imp_ok"][m].sum()),
            })
    write_csv(args.out / "website_attempts.csv", attempts)
    write_csv(args.out / "per_identity.csv", per_identity)

    plots = plot_all(args.out, website, website_centred, grid_rows, data["crops"], [r for r in args.repetition if ev.SECRET_BITS * r <= ev.PROJECTION_COUNT])
    safe = [r for r in grid_rows if r["impostor_accepts"] == 0]
    best = min(safe, key=lambda r: (r["frr_percent"], r["ber_eer_percent"])) if safe else None
    website_rows = [r for r in grid_rows if r["weights"] in (WEBSITE_LABEL, WEBSITE_LABEL + CENTRED_SUFFIX) and r["repetition"] == ev.WEBSITE_REPETITION]
    bands = decoder_bands(website)
    write_csv(args.out / "decoder_bands.csv", bands)
    write_report(args.out, args, data, split, grid_rows, website_rows, best, time.time() - started, bands)
    print(f"\nreport: {args.out / 'laporan_lfw.md'}")

    if args.copy_to:
        args.copy_to.mkdir(parents=True, exist_ok=True)
        for name in ["laporan_lfw.md", *plots, "grid.csv"]:
            shutil.copy2(args.out / name, args.copy_to / name)
        print(f"copied report and plots to {args.copy_to}")


if __name__ == "__main__":
    main()
