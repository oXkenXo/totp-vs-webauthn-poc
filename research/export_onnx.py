"""Exports a pretrained CNN as a feature model to compare against the website's fused features (no training).

Usage:
    python export_onnx.py                      # ResNet-18 ImageNet, mean from research/data
    python export_onnx.py --weights my.pt      # a fine-tuned checkpoint later on

Writes public/models/periocular.onnx and public/models/periocular.json, which
`evaluate.py --features onnx` reads. The website does not use them: it always uses the
LCN + CLAHE + LBP fusion.
"""

from __future__ import annotations

import argparse
import json
from pathlib import Path

import cv2
import numpy as np
import torch
import torchvision

from periocular_crop import CROP_HEIGHT, CROP_WIDTH

HERE = Path(__file__).resolve().parent

# Grayscale crops are repeated over 3 channels and normalised with the ImageNet average.
PIXEL_MEAN = 0.449
PIXEL_STD = 0.226


def build_model(weights: Path | None) -> torch.nn.Module:
    model = torchvision.models.resnet18(weights=None if weights else torchvision.models.ResNet18_Weights.DEFAULT)
    model.fc = torch.nn.Identity()  # 512-d embedding instead of ImageNet classes

    if weights:
        model.load_state_dict(torch.load(weights, map_location="cpu"), strict=False)

    return model.eval()


def population_mean(model: torch.nn.Module, data_dir: Path) -> list[float] | None:
    """Average embedding over the recorded crops, so the website's sign bits are balanced."""
    files = sorted(data_dir.glob("*/*/*.png"))

    if not files:
        print("No crops in research/data: exporting without an embedding mean.")
        return None

    batch = []

    for path in files:
        crop = cv2.imread(str(path), cv2.IMREAD_GRAYSCALE).astype(np.float32) / 255
        batch.append(np.repeat(((crop - PIXEL_MEAN) / PIXEL_STD)[None], 3, axis=0))

    with torch.no_grad():
        embeddings = model(torch.from_numpy(np.stack(batch))).numpy()

    print(f"Embedding mean from {len(files)} crops.")
    return embeddings.mean(axis=0).round(6).tolist()


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--weights", type=Path)
    parser.add_argument("--data", type=Path, default=HERE / "data")
    parser.add_argument("--out", type=Path, default=HERE.parent / "public/models")
    parser.add_argument("--version", default="resnet18-imagenet-v1")
    args = parser.parse_args()

    model = build_model(args.weights)
    args.out.mkdir(parents=True, exist_ok=True)
    dummy = torch.zeros(1, 3, CROP_HEIGHT, CROP_WIDTH)

    torch.onnx.export(
        model,
        dummy,
        args.out / "periocular.onnx",
        input_names=["input"],
        output_names=["embedding"],
        opset_version=17,
    )

    meta = {
        "version": args.version,
        "inputWidth": CROP_WIDTH,
        "inputHeight": CROP_HEIGHT,
        "channels": 3,
        "pixelMean": PIXEL_MEAN,
        "pixelStd": PIXEL_STD,
        "embeddingDim": 512,
        "embeddingMean": population_mean(model, args.data),
    }
    (args.out / "periocular.json").write_text(json.dumps(meta))
    print(f"Wrote {args.out / 'periocular.onnx'} and periocular.json (version {args.version}).")


if __name__ == "__main__":
    main()
