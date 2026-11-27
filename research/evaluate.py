"""Feasibility study: are eye-region features from a plain webcam stable enough to derive a key?

Usage:
    python evaluate.py                                   # fusion (the website default)
    python evaluate.py --features all                    # fusion + every single method + a comparison table
    python evaluate.py --features lbp-hist clahe-grid    # selected methods
    python evaluate.py --features onnx                   # the exported model in public/models/

Reads research/data/<subject>/session<N>/*.png (from record.py) and reports:
1. Similarity: cosine similarity of genuine pairs (same person, different session) vs impostor
   pairs (different people), with the EER.
2. Key recovery: the same fuzzy extractor as the website (SimHash + repetition code with
   soft-decision decoding). Each person enrolls on one session; login attempts use frames
   from their other sessions (genuine) and from other people (impostor). Reports the false
   reject rate (FRR) and false accept rate (FAR) of actually recovering the key, for soft
   decoding (the website) and plain majority voting (for comparison).
3. Per account: bit error rate and FRR of every enrolled person, since accuracy differs
   between people (glasses, lashes, skin texture, how still they hold their head).
4. Conditions (when sessions are named <condition>-<N>, e.g. glasses-1 / no-glasses-1 from
   record.py --condition): FRR per login condition with one template against one template
   per condition, and the FAR of both.

The SimHash hyperplanes here come from NumPy's RNG rather than the website's PRNG; the
statistics are equivalent, but helper data from one cannot be used in the other.

Outputs are written to research/results/.
"""

from __future__ import annotations

import argparse
import csv
import itertools
import json
from pathlib import Path

import cv2
import numpy as np

HERE = Path(__file__).resolve().parent

# Same values as PERIOCULAR_CONFIG in resources/js/periocular/config.js.
GRID_WIDTH, GRID_HEIGHT = 48, 24
PROJECTION_COUNT = 2048
SECRET_BITS = 128
WEBSITE_REPETITION = 5
ENROLL_FRAMES = 40  # enrollStages x enrollFrames
LOGIN_FRAMES = 15
LCN_RADIUS, LCN_EPSILON, LCN_CLIP = 3, 0.05, 3.0
CLAHE_TILES_X, CLAHE_TILES_Y, CLAHE_CLIP_LIMIT = 4, 2, 2.0
LBP_CELLS_X, LBP_CELLS_Y = 8, 4
FUSION_WEIGHTS = {"lcn": 0.5, "clahe": 0.2, "lbp": 0.3}
FEATURE_METHODS = ["fusion", "lcn-grid", "clahe-grid", "lbp-hist", "pixel-grid"]


def load_dataset(data_dir: Path) -> dict[str, dict[str, list[np.ndarray]]]:
    dataset: dict[str, dict[str, list[np.ndarray]]] = {}

    for subject_dir in sorted(p for p in data_dir.iterdir() if p.is_dir()):
        sessions = {}

        for session_dir in sorted(p for p in subject_dir.iterdir() if p.is_dir()):
            crops = [cv2.imread(str(f), cv2.IMREAD_GRAYSCALE).astype(np.float32) / 255 for f in sorted(session_dir.glob("*.png"))]

            if crops:
                sessions[session_dir.name] = crops

        if len(sessions) >= 2:
            dataset[subject_dir.name] = sessions
        else:
            print(f"skipping {subject_dir.name}: needs at least 2 sessions")

    if len(dataset) < 2:
        raise SystemExit("Need at least 2 people with 2+ sessions each in research/data.")

    return dataset


def pixel_grid_extractor():
    def extract(crop: np.ndarray) -> np.ndarray:
        small = cv2.resize(crop, (GRID_WIDTH, GRID_HEIGHT), interpolation=cv2.INTER_AREA).ravel()
        small = (small - small.mean()) / (small.std() or 1)
        return small / np.linalg.norm(small)

    return extract


def local_contrast_normalize(grid: np.ndarray, radius: int = LCN_RADIUS, epsilon: float = LCN_EPSILON, clip: float = LCN_CLIP) -> np.ndarray:
    """Same as localContrastNormalize() in features.js: windows clipped at the border, divided by their real size."""
    h, w = grid.shape
    table = np.pad(grid.cumsum(0).cumsum(1), ((1, 0), (1, 0)))
    table_sq = np.pad((grid**2).cumsum(0).cumsum(1), ((1, 0), (1, 0)))
    y0, x0 = np.meshgrid(np.clip(np.arange(h) - radius, 0, h - 1), np.clip(np.arange(w) - radius, 0, w - 1), indexing="ij")
    y1, x1 = np.meshgrid(np.clip(np.arange(h) + radius, 0, h - 1), np.clip(np.arange(w) + radius, 0, w - 1), indexing="ij")

    def box(t: np.ndarray) -> np.ndarray:
        return t[y1 + 1, x1 + 1] - t[y0, x1 + 1] - t[y1 + 1, x0] + t[y0, x0]

    n = (y1 - y0 + 1) * (x1 - x0 + 1)
    mean = box(table) / n
    variance = np.maximum(box(table_sq) / n - mean**2, 0)
    return np.clip((grid - mean) / (np.sqrt(variance) + epsilon), -clip, clip)


def clahe(crop: np.ndarray, tiles_x: int = CLAHE_TILES_X, tiles_y: int = CLAHE_TILES_Y, clip_limit: float = CLAHE_CLIP_LIMIT) -> np.ndarray:
    """Same as clahe() in resources/js/periocular/descriptors.js (not cv2.createCLAHE, so the two match exactly)."""
    levels_count = 256
    h, w = crop.shape
    tile_h, tile_w = h // tiles_y, w // tiles_x
    area = tile_h * tile_w
    limit = max(1.0, clip_limit * area / levels_count)
    levels = np.clip(np.floor(crop.astype(np.float64) * levels_count), 0, levels_count - 1).astype(int)
    curves = np.zeros((tiles_y, tiles_x, levels_count))

    for ty in range(tiles_y):
        for tx in range(tiles_x):
            tile = levels[ty * tile_h : (ty + 1) * tile_h, tx * tile_w : (tx + 1) * tile_w]
            histogram = np.bincount(tile.ravel(), minlength=levels_count).astype(np.float64)
            excess = np.maximum(histogram - limit, 0).sum()
            curves[ty, tx] = np.cumsum(np.minimum(histogram, limit) + excess / levels_count) / area

    def neighbours(size: int, tile: int, tiles: int):
        f = (np.arange(size) + 0.5) / tile - 0.5
        f0 = np.floor(f)
        return np.clip(f0, 0, tiles - 1).astype(int), np.clip(f0 + 1, 0, tiles - 1).astype(int), np.clip(f - f0, 0, 1)

    ty0, ty1, ay = neighbours(h, tile_h, tiles_y)
    tx0, tx1, ax = neighbours(w, tile_w, tiles_x)
    ay, ax = ay[:, None], ax[None, :]

    def at(ty: np.ndarray, tx: np.ndarray) -> np.ndarray:
        return curves[ty[:, None], tx[None, :], levels]

    return (1 - ay) * ((1 - ax) * at(ty0, tx0) + ax * at(ty0, tx1)) + ay * ((1 - ax) * at(ty1, tx0) + ax * at(ty1, tx1))


# Neighbours of the 3x3 LBP operator as (dx, dy), clockwise from the top-left; bit i is neighbour i.
LBP_OFFSETS = [(-1, -1), (0, -1), (1, -1), (1, 0), (1, 1), (0, 1), (-1, 1), (-1, 0)]
LBP_BINS = 59


def _uniform_bins() -> np.ndarray:
    table, next_bin = np.zeros(256, dtype=int), 0
    for code in range(256):
        transitions = sum(((code >> b) & 1) != ((code >> ((b + 1) % 8)) & 1) for b in range(8))
        if transitions <= 2:
            table[code], next_bin = next_bin, next_bin + 1
        else:
            table[code] = LBP_BINS - 1
    return table


UNIFORM_BIN = _uniform_bins()


def lbp_histogram(crop: np.ndarray, cells_x: int = LBP_CELLS_X, cells_y: int = LBP_CELLS_Y) -> np.ndarray:
    """Same as lbpHistogram() in descriptors.js: per-cell uniform LBP histograms, Hellinger, shared texture removed."""
    h, w = crop.shape
    centre = crop[1:-1, 1:-1]
    codes = np.zeros(centre.shape, dtype=int)

    for bit, (dx, dy) in enumerate(LBP_OFFSETS):
        codes |= (crop[1 + dy : h - 1 + dy, 1 + dx : w - 1 + dx] >= centre).astype(int) << bit

    ys, xs = np.meshgrid(np.arange(1, h - 1), np.arange(1, w - 1), indexing="ij")
    cells = (ys * cells_y // h) * cells_x + (xs * cells_x // w)
    histogram = np.zeros((cells_x * cells_y, LBP_BINS))
    np.add.at(histogram, (cells.ravel(), UNIFORM_BIN[codes.ravel()]), 1)
    hellinger = np.sqrt(histogram / np.maximum(histogram.sum(axis=1, keepdims=True), 1))
    return (hellinger - hellinger.mean(axis=0, keepdims=True)).ravel()


def box_blur3(image: np.ndarray) -> np.ndarray:
    """3x3 mean filter with windows clipped at the border. Same as boxBlur3() in descriptors.js."""
    h, w = image.shape
    padded = np.pad(image.astype(np.float64), 1)
    counts = np.pad(np.ones((h, w)), 1)
    sums = sum(padded[1 + dy : h + 1 + dy, 1 + dx : w + 1 + dx] for dy in (-1, 0, 1) for dx in (-1, 0, 1))
    n = sum(counts[1 + dy : h + 1 + dy, 1 + dx : w + 1 + dx] for dy in (-1, 0, 1) for dx in (-1, 0, 1))
    return sums / n


def standardize_and_normalize(values: np.ndarray) -> np.ndarray:
    values = (values - values.mean()) / (values.std() or 1)
    return values / np.linalg.norm(values)


def clahe_grid_extractor():
    def extract(crop: np.ndarray) -> np.ndarray:
        equalized = clahe(crop).astype(np.float32)
        small = cv2.resize(equalized, (GRID_WIDTH, GRID_HEIGHT), interpolation=cv2.INTER_AREA).ravel()
        return standardize_and_normalize(small.astype(np.float64))

    return extract


def lbp_hist_extractor():
    def extract(crop: np.ndarray) -> np.ndarray:
        return standardize_and_normalize(lbp_histogram(crop))

    return extract


def fusion_extractor(weights: dict[str, float] = FUSION_WEIGHTS):
    """Same as createFusionExtractor() in features.js: unit-length parts scaled by sqrt(weight), concatenated."""
    total = sum(weights.values())
    parts = [
        (weights["lcn"], lcn_grid_extractor()),
        (weights["clahe"], clahe_grid_extractor()),
        (weights["lbp"], lambda crop: standardize_and_normalize(lbp_histogram(box_blur3(crop)))),
    ]

    def extract(crop: np.ndarray) -> np.ndarray:
        return np.concatenate([part(crop) * np.sqrt(weight / total) for weight, part in parts if weight > 0])

    return extract


def lcn_grid_extractor():
    def extract(crop: np.ndarray) -> np.ndarray:
        small = cv2.resize(crop, (GRID_WIDTH, GRID_HEIGHT), interpolation=cv2.INTER_AREA).astype(np.float64)
        small = local_contrast_normalize(small).ravel()
        small = (small - small.mean()) / (small.std() or 1)
        return small / np.linalg.norm(small)

    return extract


def onnx_extractor(model_dir: Path):
    import onnxruntime as ort

    meta = json.loads((model_dir / "periocular.json").read_text())
    session = ort.InferenceSession(str(model_dir / "periocular.onnx"))
    input_name = session.get_inputs()[0].name
    mean = np.array(meta["embeddingMean"], dtype=np.float32) if meta.get("embeddingMean") else 0
    channels = meta.get("channels", 3)

    def extract(crop: np.ndarray) -> np.ndarray:
        x = (crop - meta.get("pixelMean", 0.5)) / meta.get("pixelStd", 0.5)
        x = np.repeat(x[None, None], channels, axis=1).astype(np.float32)
        embedding = session.run(None, {input_name: x})[0].ravel() - mean
        return embedding / np.linalg.norm(embedding)

    return extract


def eer(genuine: np.ndarray, impostor: np.ndarray) -> tuple[float, float]:
    """Equal error rate: the threshold where false rejects and false accepts are equal."""
    thresholds = np.linspace(-1, 1, 2001)
    frr = np.array([np.mean(genuine < t) for t in thresholds])
    far = np.array([np.mean(impostor >= t) for t in thresholds])
    best = int(np.argmin(np.abs(frr - far)))

    return float((frr[best] + far[best]) / 2), float(thresholds[best])


class FuzzyExtractor:
    """NumPy port of resources/js/periocular/fuzzy-extractor.js."""

    def __init__(self, dimension: int, repetition: int, seed: int = 20261119):
        self.repetition = repetition
        self.code_length = SECRET_BITS * repetition
        self.planes = np.random.default_rng(seed).standard_normal((PROJECTION_COUNT, dimension))

    def enroll_templates(self, conditions: list[tuple[str, np.ndarray]], rng: np.random.Generator) -> dict:
        """Same as enroll() in fuzzy-extractor.js: one secret, one template per condition (e.g. with
        and without glasses), each keeping the bits most stable for that condition."""
        secret = rng.integers(0, 2, SECRET_BITS)
        codeword = np.repeat(secret, self.repetition)
        templates = []

        for label, features in conditions:
            projections = features @ self.planes.T
            mean, std = projections.mean(axis=0), projections.std(axis=0)
            indices = np.sort(np.argsort(-np.abs(mean) / (std + 1e-6))[: self.code_length])
            templates.append({"label": label, "indices": indices, "commitment": codeword ^ (mean[indices] > 0)})

        return {"secret": secret, "templates": templates}

    def enroll(self, features: np.ndarray, rng: np.random.Generator) -> dict:
        """A single template, flattened for the per-repetition analysis."""
        helper = self.enroll_templates([("default", features)], rng)
        return {**helper["templates"][0], "secret": helper["secret"]}

    def reproduce_templates(self, features: np.ndarray, helper: dict, soft: bool = True) -> tuple[bool, str | None, int]:
        """Same as reproduce() in fuzzy-extractor.js: tries every template, first match wins.
        Returns (unlocked, matched label, fewest bit errors seen)."""
        fewest = None

        for template in helper["templates"]:
            ok, errors = self.reproduce(features, {**template, "secret": helper["secret"]}, soft)

            if ok:
                return True, template["label"], errors

            fewest = errors if fewest is None else min(fewest, errors)

        return False, None, fewest

    def reproduce(self, features: np.ndarray, helper: dict, soft: bool = True) -> tuple[bool, int]:
        """Same as reproduce() in fuzzy-extractor.js.

        Soft decoding weighs every bit by how confident the login is about it (|mean| / std of the
        projection over the login frames), so a few bits sitting right at the boundary cannot
        outvote the clear ones. Plain majority voting (soft=False) is kept for comparison.
        """
        projections = (features @ self.planes.T)[:, helper["indices"]]
        mean, std = projections.mean(axis=0), projections.std(axis=0)
        noisy = (helper["commitment"] ^ (mean > 0)).reshape(SECRET_BITS, self.repetition)

        if soft:
            confidence = (np.abs(mean) / (std + 1e-6)).reshape(SECRET_BITS, self.repetition)
            decoded = ((np.where(noisy == 1, 1.0, -1.0) * confidence).sum(axis=1) > 0).astype(int)
        else:
            decoded = (noisy.sum(axis=1) * 2 > self.repetition).astype(int)

        errors = int((noisy != helper["secret"][:, None]).sum())
        return bool(np.array_equal(decoded, helper["secret"])), errors


def chunks(frames: list[np.ndarray], size: int) -> list[np.ndarray]:
    return [np.stack(frames[i : i + size]) for i in range(0, len(frames) - size + 1, size)]


def condition_of(session: str) -> str:
    """'glasses-2' -> 'glasses', 'no-glasses-1' -> 'no-glasses', 'session3' -> 'default' (from record.py --condition)."""
    head, _, tail = session.rpartition("-")
    return head if head and tail.isdigit() else "default"


def condition_analysis(method: str, extractor: FuzzyExtractor, features: dict, out_dir: Path) -> None:
    """One template (enrolled in the first condition only) against one template per condition, as on
    the website when 'Saya kadang memakai kacamata' is ticked. Needs people recorded in 2+ conditions,
    with 2+ sessions per condition: the first session of each condition enrolls, the rest are logins.
    Extra templates also give impostors more chances, so FAR is reported for both modes."""
    rng = np.random.default_rng(1)
    attempts: list[dict] = []
    helpers: dict[str, dict] = {}

    for subject, sessions in features.items():
        by_condition: dict[str, list[str]] = {}
        for name in sorted(sessions):
            by_condition.setdefault(condition_of(name), []).append(name)

        if len(by_condition) < 2:
            continue

        enroll_session = {condition: names[0] for condition, names in by_condition.items()}
        first = sorted(by_condition)[0]
        helpers[subject] = {
            "1 template": extractor.enroll_templates([(first, sessions[enroll_session[first]][:ENROLL_FRAMES])], rng),
            "per condition": extractor.enroll_templates(
                [(c, sessions[s][:ENROLL_FRAMES]) for c, s in sorted(enroll_session.items())], rng
            ),
        }

        for condition, names in by_condition.items():
            for name in names[1:]:
                for attempt in chunks(list(sessions[name]), LOGIN_FRAMES):
                    for mode, helper in helpers[subject].items():
                        ok, matched, errors = extractor.reproduce_templates(attempt, helper)
                        attempts.append({"account": subject, "condition": condition, "mode": mode, "genuine": True, "ok": ok})

    if not helpers:
        return

    for subject, modes in helpers.items():
        for other, sessions in features.items():
            if other != subject:
                for frames in sessions.values():
                    for attempt in chunks(list(frames), LOGIN_FRAMES):
                        for mode, helper in modes.items():
                            ok, _, _ = extractor.reproduce_templates(attempt, helper)
                            attempts.append({"account": subject, "condition": "impostor", "mode": mode, "genuine": False, "ok": ok})

    rows = []
    conditions = sorted({a["condition"] for a in attempts if a["genuine"]})

    for mode in ("1 template", "per condition"):
        for condition in conditions:
            tries = [a["ok"] for a in attempts if a["mode"] == mode and a["genuine"] and a["condition"] == condition]
            rows.append({"method": method, "mode": mode, "login_condition": condition, "attempts": len(tries), "frr_percent": round((1 - np.mean(tries)) * 100, 2)})

        impostor = [a["ok"] for a in attempts if a["mode"] == mode and not a["genuine"]]
        rows.append({"method": method, "mode": mode, "login_condition": "impostor (FAR)", "attempts": len(impostor), "frr_percent": round(np.mean(impostor) * 100, 2)})

    print(f"\nConditions (repetition {WEBSITE_REPETITION}, soft decoding): {len(helpers)} people recorded in 2+ conditions")
    print(f"  {'mode':<15}{'login condition':<18}{'attempts':>9}{'FRR / FAR':>11}")
    for row in rows:
        print(f"  {row['mode']:<15}{row['login_condition']:<18}{row['attempts']:>9}{row['frr_percent']:>10}%")

    with open(out_dir / f"conditions_{method}.csv", "w", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0]))
        writer.writeheader()
        writer.writerows(rows)


def make_extractor(method: str, model_dir: Path):
    builtin = {
        "fusion": fusion_extractor,
        "lcn-grid": lcn_grid_extractor,
        "clahe-grid": clahe_grid_extractor,
        "lbp-hist": lbp_hist_extractor,
        "pixel-grid": pixel_grid_extractor,
    }
    return builtin[method]() if method in builtin else onnx_extractor(model_dir)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--data", type=Path, default=HERE / "data")
    parser.add_argument(
        "--features",
        nargs="+",
        choices=[*FEATURE_METHODS, "onnx", "all"],
        default=["fusion"],
        help="one or more methods; 'all' runs every built-in method",
    )
    parser.add_argument("--model-dir", type=Path, default=HERE.parent / "public/models")
    parser.add_argument("--repetition", type=int, nargs="+", default=[5, 7, 9])
    args = parser.parse_args()

    methods = FEATURE_METHODS if "all" in args.features else args.features
    dataset = load_dataset(args.data)
    out_dir = HERE / "results"
    out_dir.mkdir(exist_ok=True)
    summary = []

    for method in methods:
        summary.extend(evaluate_method(method, make_extractor(method, args.model_dir), dataset, args.repetition, out_dir))

    if len(methods) > 1:
        print("\n=== Comparison, soft decoding (FAR must stay 0%) ===")
        print(f"{'method':<12}{'EER':>8}  " + "  ".join(f"rep{r} FRR/FAR" for r in args.repetition))

        for method in methods:
            rows = [r for r in summary if r["method"] == method and r["decoding"] == "soft"]
            cells = "  ".join(f"{r['frr_percent']:>5}/{r['far_percent']:<5}%" for r in rows)
            print(f"{method:<12}{rows[0]['eer_percent']:>7}%  {cells}")

        with open(out_dir / "comparison.csv", "w", newline="") as handle:
            writer = csv.DictWriter(handle, fieldnames=list(summary[0]))
            writer.writeheader()
            writer.writerows(summary)

    print(f"\nResults saved to {out_dir}")


def evaluate_method(method: str, extract, dataset: dict, repetitions: list[int], out_dir: Path) -> list[dict]:
    features = {s: {k: np.stack([extract(c) for c in v]) for k, v in sessions.items()} for s, sessions in dataset.items()}
    print(f"\n### {method}: {len(features)} people")

    # 1. Similarity between session means.
    session_means = [(s, k, f.mean(axis=0) / np.linalg.norm(f.mean(axis=0))) for s, sess in features.items() for k, f in sess.items()]
    genuine, impostor = [], []

    for (s1, k1, a), (s2, k2, b) in itertools.combinations(session_means, 2):
        (genuine if s1 == s2 else impostor).append(float(a @ b))

    rate, threshold = eer(np.array(genuine), np.array(impostor))
    print(f"\nSimilarity  genuine mean {np.mean(genuine):.3f}  impostor mean {np.mean(impostor):.3f}")
    print(f"EER {rate * 100:.1f}% at cosine threshold {threshold:.3f}")

    # 2. Key recovery with the fuzzy extractor, for several repetition-code lengths and both decoders.
    #    3. Per account at the website's repetition: accuracy differs from person to person.
    dimension = next(iter(next(iter(features.values())).values())).shape[1]
    rows = []
    per_account = []

    for repetition in repetitions:
        if SECRET_BITS * repetition > PROJECTION_COUNT:
            print(f"skipping repetition {repetition}: needs more than {PROJECTION_COUNT} projections")
            continue

        extractor = FuzzyExtractor(dimension, repetition)
        # Same seed per repetition, so both decoders and all repetitions see the same secrets.
        rng = np.random.default_rng(0)
        accepts = {(kind, decoding): [] for kind in ("genuine", "impostor") for decoding in ("soft", "hard")}
        bit_errors = {"genuine": [], "impostor": []}

        for subject, sessions in features.items():
            enroll_session, *other_sessions = sorted(sessions)
            helper = extractor.enroll(sessions[enroll_session][:ENROLL_FRAMES], rng)
            account = {"genuine": [], "errors": [], "impostor": []}

            def attempt_login(frames: np.ndarray, kind: str) -> tuple[bool, int]:
                soft_ok, errors = extractor.reproduce(frames, helper, soft=True)
                hard_ok, _ = extractor.reproduce(frames, helper, soft=False)
                accepts[(kind, "soft")].append(soft_ok)
                accepts[(kind, "hard")].append(hard_ok)
                bit_errors[kind].append(errors)
                return soft_ok, errors

            for session in other_sessions:
                for attempt in chunks(list(sessions[session]), LOGIN_FRAMES):
                    ok, errors = attempt_login(attempt, "genuine")
                    account["genuine"].append(ok)
                    account["errors"].append(errors)

            for other, other_sessions_all in features.items():
                if other != subject:
                    for frames in other_sessions_all.values():
                        for attempt in chunks(list(frames), LOGIN_FRAMES):
                            account["impostor"].append(attempt_login(attempt, "impostor")[0])

            if repetition == WEBSITE_REPETITION and account["genuine"]:
                per_account.append({
                    "method": method,
                    "account": subject,
                    "genuine_attempts": len(account["genuine"]),
                    "frr_percent": round((1 - np.mean(account["genuine"])) * 100, 2),
                    "bit_error_percent": round(np.mean(account["errors"]) / extractor.code_length * 100, 2),
                    "worst_bit_error_percent": round(max(account["errors"]) / extractor.code_length * 100, 2),
                    "impostor_accepts": int(np.sum(account["impostor"])),
                })

        for decoding in ("soft", "hard"):
            rows.append({
                "method": method,
                "eer_percent": round(rate * 100, 2),
                "decoding": decoding,
                "repetition": repetition,
                "frr_percent": round((1 - np.mean(accepts[("genuine", decoding)])) * 100, 2),
                "far_percent": round(np.mean(accepts[("impostor", decoding)]) * 100, 2),
                "genuine_bit_error_percent": round(np.mean(bit_errors["genuine"]) / extractor.code_length * 100, 2),
                "impostor_bit_error_percent": round(np.mean(bit_errors["impostor"]) / extractor.code_length * 100, 2),
                "genuine_attempts": len(accepts[("genuine", decoding)]),
                "impostor_attempts": len(accepts[("impostor", decoding)]),
            })

    print("\nKey recovery (fuzzy extractor)")
    for row in rows:
        print(
            f"  repetition {row['repetition']} {row['decoding']:<4}: FRR {row['frr_percent']}%  FAR {row['far_percent']}%  "
            f"bit errors genuine {row['genuine_bit_error_percent']}% / impostor {row['impostor_bit_error_percent']}%"
        )

    if per_account:
        print(f"\nPer account (repetition {WEBSITE_REPETITION}, soft decoding, as on the website)")
        print(f"  {'account':<12}{'attempts':>9}{'FRR':>8}{'bit err':>9}{'worst':>8}{'impostor ok':>13}")
        for row in per_account:
            print(
                f"  {row['account']:<12}{row['genuine_attempts']:>9}{row['frr_percent']:>7}%{row['bit_error_percent']:>8}%"
                f"{row['worst_bit_error_percent']:>7}%{row['impostor_accepts']:>13}"
            )

        with open(out_dir / f"per_account_{method}.csv", "w", newline="") as handle:
            writer = csv.DictWriter(handle, fieldnames=list(per_account[0]))
            writer.writeheader()
            writer.writerows(per_account)

    with open(out_dir / f"key_recovery_{method}.csv", "w", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0]))
        writer.writeheader()
        writer.writerows(rows)

    try:
        import matplotlib

        matplotlib.use("Agg")
        import matplotlib.pyplot as plt

        plt.figure()
        plt.hist(genuine, bins=20, alpha=0.6, label="genuine")
        plt.hist(impostor, bins=20, alpha=0.6, label="impostor")
        plt.xlabel("cosine similarity")
        plt.legend()
        plt.title(f"Periocular similarity ({method})")
        plt.savefig(out_dir / f"similarity_{method}.png", dpi=150)
        plt.close()
    except ImportError:
        pass

    if SECRET_BITS * WEBSITE_REPETITION <= PROJECTION_COUNT:
        condition_analysis(method, FuzzyExtractor(dimension, WEBSITE_REPETITION), features, out_dir)

    return rows


if __name__ == "__main__":
    main()
