"""The website's periocular features and fitted transform, in Python: evaluation and export.

Everything here must give the same numbers as resources/js/periocular/ (features.js, descriptors.js,
transform.js, fuzzy-extractor.js). The other eval_*.py scripts use OpenCV and numpy's own random
hyperplanes; this one uses only operations that the browser repeats exactly.

Pipeline per frame: three descriptors (website fusion, texture histograms at three scales, edge
direction histograms), each averaged with its mirror image -> subtract the background mean ->
within-person whitening (one matrix, fitted here) -> unit length -> 8192 hyperplanes.

    research/.venv/Scripts/python -I research/website_transform.py --compare   # settings on LFW
    research/.venv/Scripts/python -I research/website_transform.py --export    # writes public/models/periocular_transform.bin
    research/.venv/Scripts/python -I research/website_transform.py --parity 0  # and 1: test data for eval_website.mjs

The people being tested are never part of the statistics, except in --export: that file is fitted
on everyone, because the website's users are not in LFW at all.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import struct
import sys
from pathlib import Path

import cv2
import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))  # -I mode does not add the script folder

import eval_dataset as ed  # noqa: E402
import eval_features as ef  # noqa: E402
import eval_improvements as ei  # noqa: E402
import eval_tuning as et  # noqa: E402
import evaluate as ev  # noqa: E402

OUTPUT_DIMENSION = 512
PROJECTION_COUNT = 8192
PLANE_SEED = 20261119
CODE = et.CODES["had7-rs16"]
MAGIC = b"PTF1"

HOG_CELL, HOG_BLOCK, HOG_BINS, HOG_CLIP = 8, 16, 9, 0.2
LBP_TIE_TOLERANCE = 1e-5
MATRIX_BITS = 4  # 8 or 32 bits per number were no more accurate on LFW


# ---------------------------------------------------------------- features

def _hog_weights() -> np.ndarray:
    """(16, 16, 4): how much each block pixel counts for each of the block's 2 x 2 cells: a Gaussian
    around the block centre (sigma 4) times linear interpolation between the cell centres."""
    position = (np.arange(HOG_BLOCK) + 0.5) / HOG_CELL - 0.5
    near = np.stack([np.clip(1 - np.abs(position - c), 0, 1) for c in range(2)], axis=1)
    offset = np.arange(HOG_BLOCK) - HOG_BLOCK / 2 + 0.5
    gaussian = np.exp(-(offset ** 2) / (2 * 4.0 ** 2))
    return np.stack([np.outer(gaussian * near[:, cy], gaussian * near[:, cx]) for cy in range(2) for cx in range(2)], axis=2)


HOG_WEIGHTS = _hog_weights()


def edge_histogram(crops: np.ndarray) -> np.ndarray:
    """Histograms of oriented gradients of square-rooted pixels; blocks normalised, clipped at 0.2,
    normalised again; then square-rooted. Same idea and size as cv2.HOGDescriptor."""
    image = np.sqrt(np.maximum(crops.astype(np.float64), 0))
    padded = np.pad(image, ((0, 0), (1, 1), (1, 1)), mode="reflect")
    gx = padded[:, 1:-1, 2:] - padded[:, 1:-1, :-2]
    gy = padded[:, 2:, 1:-1] - padded[:, :-2, 1:-1]
    magnitude = np.sqrt(gx ** 2 + gy ** 2)
    position = (np.arctan2(gy, gx) / np.pi % 1.0) * HOG_BINS - 0.5
    low = np.floor(position)
    share = position - low
    low = low.astype(np.int64)
    n, h, w = image.shape
    votes = np.zeros((n, h, w, HOG_BINS))
    np.put_along_axis(votes, (low % HOG_BINS)[..., None], (magnitude * (1 - share))[..., None], axis=3)
    np.put_along_axis(votes, ((low + 1) % HOG_BINS)[..., None], (magnitude * share)[..., None], axis=3)

    blocks = []
    for y in range(0, h - HOG_BLOCK + 1, HOG_CELL):
        for x in range(0, w - HOG_BLOCK + 1, HOG_CELL):
            block = np.einsum("nyxb,yxc->ncb", votes[:, y:y + HOG_BLOCK, x:x + HOG_BLOCK], HOG_WEIGHTS).reshape(n, -1)
            block = np.minimum(block / (np.linalg.norm(block, axis=1, keepdims=True) + 0.01), HOG_CLIP)
            blocks.append(block / (np.linalg.norm(block, axis=1, keepdims=True) + 1e-3))
    return np.sqrt(np.concatenate(blocks, axis=1))


def texture_histogram(crops: np.ndarray) -> np.ndarray:
    """eval_features.lbp_histograms, except that equal pixels are always a tie, whatever the rounding."""
    padded = np.pad(crops.astype(np.float64), ((0, 0), (1, 1), (1, 1)), mode="reflect")
    rows = (padded[:, :, :-2] + 2 * padded[:, :, 1:-1] + padded[:, :, 2:]) / 4
    blurred = (rows[:, :-2] + 2 * rows[:, 1:-1] + rows[:, 2:]) / 4
    n, h, w = blurred.shape
    cx, cy = ef.LBP_CELLS
    cell = (np.arange(h)[:, None] * cy // h) * cx + (np.arange(w)[None, :] * cx // w)
    out = []
    for r in ef.LBP_RADII:
        edge = np.pad(blurred, ((0, 0), (r, r), (r, r)), mode="edge")
        code = np.zeros((n, h, w), dtype=np.int64)
        for bit, (dy, dx) in enumerate([(-r, -r), (-r, 0), (-r, r), (0, r), (r, r), (r, 0), (r, -r), (0, -r)]):
            code |= (edge[:, r + dy:r + dy + h, r + dx:r + dx + w] >= blurred - LBP_TIE_TOLERANCE).astype(np.int64) << bit
        flat = (cell[None] * 59 + ef.UNIFORM[code]).reshape(n, -1) + (np.arange(n) * cx * cy * 59)[:, None]
        out.append(np.sqrt(np.bincount(flat.ravel(), minlength=n * cx * cy * 59).reshape(n, -1) / (h * w / (cx * cy))))
    return np.concatenate(out, axis=1)


PARTS = (ef.website, texture_histogram, edge_histogram)


def features(crops: np.ndarray) -> np.ndarray:
    """crops: (N, 48, 96) in [0, 1]. Each part: zero mean, unit length, plus the same of the mirror image."""
    if len(crops) > 200:  # keeps memory use low
        return np.concatenate([features(crops[i:i + 200]) for i in range(0, len(crops), 200)])
    pieces = []
    for part in PARTS:
        total = 0
        for version in (crops, crops[:, :, ::-1].copy()):
            values = part(version).astype(np.float64)
            values -= values.mean(axis=1, keepdims=True)
            total = total + values / (np.linalg.norm(values, axis=1, keepdims=True) + 1e-9)
        pieces.append(total / np.linalg.norm(total, axis=1, keepdims=True))
    return np.concatenate(pieces, axis=1).astype(np.float32)


# ---------------------------------------------------------------- transform

def fit(background: np.ndarray, labels: np.ndarray, dimension: int = OUTPUT_DIMENSION) -> tuple[np.ndarray, np.ndarray]:
    """(mean, projection matrix) of the within-person whitening; same as eval_features.fit_linear("wccn")."""
    mean = background.mean(axis=0, dtype=np.float64)
    centred = background - mean.astype(np.float32)  # 32-bit keeps memory use low
    values, vectors = np.linalg.eigh((centred @ centred.T).astype(np.float64))
    values, vectors = values[-dimension:][::-1], vectors[:, -dimension:][:, ::-1]
    s = np.sqrt(np.maximum(values, 1e-12))
    basis = (centred.T @ vectors.astype(np.float32) / s) / (s / np.sqrt(len(background) - 1))
    whitened = centred @ basis

    people, index, counts = np.unique(labels, return_inverse=True, return_counts=True)
    sums = np.zeros((len(people), dimension))
    np.add.at(sums, index, whitened)
    residual = (whitened - (sums / counts[:, None])[index])[counts[index] >= 2]
    within = residual.T @ residual / len(residual) + et.WITHIN_REGULARIZATION * np.eye(dimension)
    w_values, w_vectors = np.linalg.eigh(within)
    return mean.astype(np.float32), (basis @ (w_vectors / np.sqrt(w_values))).astype(np.float32)


def quantize(matrix: np.ndarray, bits: int) -> tuple[np.ndarray, np.ndarray]:
    """Signed integers and one scale per output direction."""
    limit = 2 ** (bits - 1) - 1
    # Clip the few extreme values: with few levels, a scale set by the single largest value wastes most of them.
    scale = np.minimum(np.abs(matrix).max(axis=0), (6 if bits >= 8 else 3) * matrix.std(axis=0)) / limit
    return np.clip(np.round(matrix / scale), -limit, limit).astype(np.int8), scale.astype(np.float32)


def apply(values: np.ndarray, mean: np.ndarray, matrix: np.ndarray) -> np.ndarray:
    return ei._unit((values - mean) @ matrix)


def website_planes(count: int, dimension: int, seed: int = PLANE_SEED) -> np.ndarray:
    """The hyperplanes of gaussianStream() in fuzzy-extractor.js (mulberry32 + Box-Muller)."""
    n = count * dimension + (count * dimension) % 2
    mask = np.uint64(0xFFFFFFFF)
    state = (np.uint64(seed) + np.arange(1, n + 1, dtype=np.uint64) * np.uint64(0x6D2B79F5)) & mask
    t = ((state ^ (state >> np.uint64(15))) * (state | np.uint64(1))) & mask
    t ^= (t + (((t ^ (t >> np.uint64(7))) * (t | np.uint64(61))) & mask)) & mask
    uniform = ((t ^ (t >> np.uint64(14))) & mask).astype(np.float64) / 4294967296
    radius = np.sqrt(-2 * np.log(np.where(uniform[0::2] == 0, 1e-12, uniform[0::2])))
    theta = 2 * np.pi * uniform[1::2]
    values = np.stack([radius * np.cos(theta), radius * np.sin(theta)], axis=1).ravel()
    return values[:count * dimension].reshape(count, dimension).astype(np.float32)


# ---------------------------------------------------------------- evaluation

def load(out: Path) -> dict:
    data = dict(np.load(out / "crops.npz", allow_pickle=False))
    extra = dict(np.load(out / "crops_latar.npz", allow_pickle=False))
    ids = data["identities"]
    split = ed.split_protocol(ids, 6, 5, 10, 0)
    names = list(split)
    return {
        "crops": data["crops"].astype(np.float32) / 255, "ids": ids,
        "extra": extra["crops"].astype(np.float32) / 255, "extra_ids": extra["identities"],
        "folds": [{n: split[n] for n in names[0::2]}, {n: split[n] for n in names[1::2]}],
    }


def background_of(d: dict, test: np.ndarray, extra: np.ndarray, fold: dict) -> tuple[np.ndarray, np.ndarray]:
    outside, keep = ~np.isin(d["ids"], list(fold)), ~np.isin(d["extra_ids"], list(fold))
    return np.concatenate([test[outside], extra[keep]]), np.concatenate([d["ids"][outside], d["extra_ids"][keep]])


def attempts(projections: np.ndarray, fold: dict, enroll_photos: int, selection: str, weighting: str, seed: int) -> dict:
    """projections: (photos, frames, count). Frames stand for the camera frames of one session."""
    rng = np.random.default_rng(seed)
    length = ei.code_length(CODE)
    names = list(fold)
    owner = np.concatenate([[i] * len(fold[n]["probes"]) for i, n in enumerate(names)])
    probes = np.concatenate([fold[n]["probes"] for n in names])
    login_mean, login_std = projections.mean(axis=1), projections.std(axis=1)
    confidence = np.abs(login_mean) if weighting == "mean" else np.abs(login_mean) / (login_std + 1e-6)
    out = {k: [] for k in ("gen_ok", "gen_ber", "imp_ok", "imp_ber")}
    for i, name in enumerate(names):
        enroll = projections[fold[name]["order"][:enroll_photos]].reshape(-1, projections.shape[2])
        mean = enroll.mean(axis=0)
        reliability = np.abs(mean) if selection == "mean" else np.abs(mean) / (enroll.std(axis=0) + 1e-6)
        indices = np.sort(np.argsort(-reliability, kind="stable")[:length])
        message, codeword = ei.make_codeword(CODE, rng)
        commitment = codeword ^ (mean[indices] > 0)
        for kind, rows in (("gen", fold[name]["probes"]), ("imp", probes[owner != i])):
            cells = np.ix_(rows, indices)
            noisy = commitment[None] ^ (login_mean[cells] > 0)
            ok, _ = ei.decode(CODE, noisy, confidence[cells], message)
            out[f"{kind}_ok"].append(ok)
            out[f"{kind}_ber"].append((noisy != codeword[None]).mean(axis=1))
    return {k: np.concatenate(v) for k, v in out.items()}


def line(label: str, r: dict) -> str:
    s = ef.summary(r)
    return (f"  {label:<62} pemilik ditolak {s['frr_percent']:>5}%  orang lain diterima {s['impostor_accepts']:>4} ({s['far_percent']}%)  "
            f"bit salah {s['genuine_ber_mean_percent']}% / {s['impostor_ber_mean_percent']}%")


def compare(out: Path) -> None:
    d = load(out)
    ours, theirs = edge_histogram(d["crops"][:200]), ef.hog(d["crops"][:200])
    print(f"edge histogram vs OpenCV: correlation {np.corrcoef(ours.ravel(), theirs.ravel())[0, 1]:.4f}")
    test, extra = features(d["crops"]), features(d["extra"])
    shifted = np.stack([features(np.stack([et.shifted_versions(c)[v] for c in d["crops"]])) for v in range(len(et.SHIFTS))], axis=1)
    planes = website_planes(PROJECTION_COUNT, OUTPUT_DIMENSION)
    merged: dict[str, list] = {}
    for k, fold in enumerate(d["folds"]):
        mean, matrix = fit(*background_of(d, test, extra, fold))
        for bits in (32, 8, 4):
            used = matrix if bits == 32 else (lambda q: q[0].astype(np.float32) * q[1])(quantize(matrix, bits))
            p = (apply(test, mean, used) @ planes.T)[:, None]
            for selection in ("own", "mean") if bits != 8 else ("own",):
                merged.setdefault(f"{bits} bit per angka, pilih bit: {selection}", []).append(attempts(p, fold, 5, selection, "mean", k))
        p = (apply(shifted.reshape(-1, shifted.shape[2]), mean, matrix) @ planes.T).reshape(len(test), -1, PROJECTION_COUNT)
        for photos in (5, 1):
            for selection in ("own", "mean"):
                for weighting in ("own", "mean"):
                    merged.setdefault(f"bingkai geser, daftar {photos} foto, pilih {selection}, bobot {weighting}", []).append(
                        attempts(p, fold, photos, selection, weighting, k))
        print(f"fold {k + 1} done", flush=True)
    for label, parts in merged.items():
        print(line(label, et.merge(parts)))


# ---------------------------------------------------------------- export

def pack(mean: np.ndarray, matrix: np.ndarray) -> bytes:
    """PTF1 | input size | output size | mean | scale per output | matrix, row by row, two numbers per byte."""
    values, scale = quantize(matrix, MATRIX_BITS)
    nibbles = (values.ravel() + 8).astype(np.uint8)
    packed = nibbles[0::2] | (nibbles[1::2] << 4)
    header = MAGIC + struct.pack("<II", *matrix.shape)
    return header + mean.astype("<f4").tobytes() + scale.astype("<f4").tobytes() + packed.tobytes()


def cached_features(d: dict, out: Path) -> tuple[np.ndarray, np.ndarray]:
    """Features of the test and background crops; computing them takes a minute. Delete the file after changing features()."""
    cache = out / "fitur_website.npz"
    if cache.exists():
        stored = np.load(cache, allow_pickle=False)
        return stored["test"], stored["extra"]
    test, extra = features(d["crops"]), features(d["extra"])
    np.savez(cache, test=test, extra=extra)
    return test, extra


def export(out: Path, target: Path) -> None:
    d = load(out)
    test, extra = cached_features(d, out)
    data = pack(*fit(np.concatenate([test, extra]), np.concatenate([d["ids"], d["extra_ids"]])))
    target.write_bytes(data)
    print(f"wrote {target}: {len(data) / 1e6:.1f} MB, {len(test) + len(extra)} photos")
    print(f"put this in config.js (transform.sha256): {hashlib.sha256(data).hexdigest()}")


def parity(out: Path, k: int) -> None:
    """Crops, protocol and the transform for one half of the people, for research/eval_website.mjs."""
    d = load(out)
    test, extra = cached_features(d, out)
    folder = out / "paritas"
    folder.mkdir(exist_ok=True)
    (folder / "crops.bin").write_bytes(np.round(d["crops"] * 255).astype(np.uint8).tobytes())
    (folder / "features.bin").write_bytes(test[:20].astype("<f4").tobytes())
    fold = d["folds"][k]
    mean, matrix = fit(*background_of(d, test, extra, fold))
    del extra
    (folder / f"transform{k}.bin").write_bytes(pack(mean, matrix))
    values, scale = quantize(matrix, MATRIX_BITS)
    projections = apply(test, mean, values.astype(np.float32) * scale).astype(np.float32) @ website_planes(PROJECTION_COUNT, OUTPUT_DIMENSION).T
    result = attempts(projections[:, None], fold, 5, "own", "mean", k)
    (folder / f"protocol{k}.json").write_text(json.dumps({
        "dimension": test.shape[1],
        "people": [{"enroll": f["order"][:5].tolist(), "probes": f["probes"].tolist()} for f in fold.values()],
        "genuine_accepted": int(result["gen_ok"].sum()), "genuine": len(result["gen_ok"]),
        "impostor_accepted": int(result["imp_ok"].sum()), "impostor": len(result["imp_ok"]),
        "projections": projections[0, :8].tolist(),
    }), encoding="utf-8")
    print(line(f"kelompok {k + 1}", result), flush=True)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--out", type=Path, default=HERE / "results/lfw")
    parser.add_argument("--compare", action="store_true")
    parser.add_argument("--export", action="store_true")
    parser.add_argument("--parity", type=int, choices=[0, 1], help="which half of the people")
    parser.add_argument("--target", type=Path, default=HERE.parent / "public/models/periocular_transform.bin")
    args = parser.parse_args()
    if args.compare:
        compare(args.out)
    if args.export:
        export(args.out, args.target)
    if args.parity is not None:
        parity(args.out, args.parity)


if __name__ == "__main__":
    main()
