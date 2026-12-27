"""How should the website combine several enrollment sessions? One LFW photo stands for one session.

Every session becomes its own template; all templates lock the same secret. Compared at login:
  satu-satu  each template is decoded on its own, any success opens (the website before)
  gabungan   the templates' soft votes for each code bit are added up, then decoded once
  keduanya   both of the above
Needs the files of `website_transform.py --parity 0` and `--parity 1`.

    research/.venv/Scripts/python -I research/eval_sessions.py 0     (and 1; saves results per half)
    research/.venv/Scripts/python -I research/eval_sessions.py sum
"""

from __future__ import annotations

import json
import struct
import sys
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))  # -I mode does not add the script folder

import eval_improvements as ei  # noqa: E402
import website_transform as wt  # noqa: E402

OUT = HERE / "results/lfw"
SESSIONS = (1, 2, 3, 4, 5)


def read_transform(path: Path) -> tuple[np.ndarray, np.ndarray]:
    """Inverse of website_transform.pack()."""
    data = path.read_bytes()
    n, m = struct.unpack("<II", data[4:12])
    mean, scale = np.frombuffer(data, "<f4", n, 12), np.frombuffer(data, "<f4", m, 12 + 4 * n)
    packed = np.frombuffer(data, np.uint8, offset=12 + 4 * (n + m))
    values = np.empty(n * m, np.float32)
    values[0::2], values[1::2] = (packed & 15).astype(np.float32) - 8, (packed >> 4).astype(np.float32) - 8
    return mean, values.reshape(n, m) * scale


def run(half: int) -> dict:
    protocol = json.loads((OUT / f"paritas/protocol{half}.json").read_text(encoding="utf-8"))
    test = np.load(OUT / "fitur_website.npz", allow_pickle=False)["test"]
    mean, matrix = read_transform(OUT / f"paritas/transform{half}.bin")
    projections = wt.apply(test, mean, matrix).astype(np.float32) @ wt.website_planes(wt.PROJECTION_COUNT, wt.OUTPUT_DIMENSION).T
    del test, matrix
    people = protocol["people"]
    probes = np.array([p for person in people for p in person["probes"]])
    owner = np.array([i for i, person in enumerate(people) for _ in person["probes"]])
    rng, length = np.random.default_rng(half), ei.code_length(wt.CODE)
    count = {f"{way} {k}": np.zeros(2, int) for way in ("satu-satu", "gabungan", "keduanya") for k in SESSIONS}

    for i, person in enumerate(people):
        message, codeword = ei.make_codeword(wt.CODE, rng)
        votes = np.zeros((len(probes), length), np.float32)
        any_single = np.zeros(len(probes), bool)
        any_joint = np.zeros(len(probes), bool)
        for k, photo in enumerate(person["enroll"], 1):
            enrolled = projections[photo]
            indices = np.sort(np.argsort(-np.abs(enrolled), kind="stable")[:length])
            commitment = codeword ^ (enrolled[indices] > 0)
            # Positive: commitment XOR login bit is 0.
            soft = np.where(commitment == 1, 1, -1).astype(np.float32) * projections[np.ix_(probes, indices)]
            votes += soft
            any_single |= ei.decode(wt.CODE, soft < 0, np.abs(soft), message)[0]
            joint = ei.decode(wt.CODE, votes < 0, np.abs(votes), message)[0]
            any_joint |= joint
            for way, ok in (("satu-satu", any_single), ("gabungan", joint), ("keduanya", any_single | joint)):
                count[f"{way} {k}"] += [int((~ok)[owner == i].sum()), int(ok[owner != i].sum())]

    genuine, impostor = len(probes), len(probes) * (len(people) - 1)
    return {"genuine": genuine, "impostor": impostor, "count": {k: v.tolist() for k, v in count.items()}}


if __name__ == "__main__":
    if sys.argv[1] != "sum":
        half = int(sys.argv[1])
        (OUT / f"sesi{half}.json").write_text(json.dumps(run(half)), encoding="utf-8")
    else:
        halves = [json.loads((OUT / f"sesi{h}.json").read_text(encoding="utf-8")) for h in (0, 1)]
        genuine, impostor = (sum(h[key] for h in halves) for key in ("genuine", "impostor"))
        for name in halves[0]["count"]:
            rejected, accepted = (sum(h["count"][name][j] for h in halves) for j in (0, 1))
            print(f"{name:<12} sesi: pemilik ditolak {rejected / genuine:6.1%}   orang lain diterima {accepted:>4}/{impostor} ({accepted / impostor:.3%})")
