"""Records eye-region crops from the webcam for the feasibility study.

Usage:
    python record.py --subject keanu --session 1 --frames 60
    python record.py --subject keanu --session 1 --condition glasses
    python record.py --subject keanu --session 1 --condition no-glasses

Crops are saved to research/data/<subject>/session<N>/NNN.png, or <condition>-<N>/ with
--condition (grayscale, 96x48), only from frames with exactly one face and open eyes. Record
2-3 sessions per person (per condition), at different times or lighting, and only with the
person's written consent. research/data is git-ignored.
"""

from __future__ import annotations

import argparse
import math
import time
from pathlib import Path

import cv2
import numpy as np

from periocular_crop import CAPTURE_MAX_BLINK, create_landmarker, crop_periocular, detect, placement, quality_problem

HERE = Path(__file__).resolve().parent


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--subject", required=True, help="short id, e.g. keanu (no real full names)")
    parser.add_argument("--session", type=int, required=True)
    parser.add_argument(
        "--condition",
        help="e.g. glasses or no-glasses; evaluate.py then compares one template against one per condition",
    )
    parser.add_argument("--frames", type=int, default=60)
    parser.add_argument("--interval", type=float, default=0.15, help="seconds between saved crops")
    parser.add_argument("--camera", type=int, default=0)
    parser.add_argument("--model", type=Path, default=HERE.parent / "public/models/face_landmarker.task")
    parser.add_argument(
        "--no-quality-gate",
        action="store_true",
        help="also save turned/tilted or badly lit frames, e.g. to measure the effect of head angle",
    )
    args = parser.parse_args()

    if args.condition and not args.condition.replace("-", "").isalnum():
        parser.error("--condition may only contain letters, digits and dashes")

    session_dir = f"{args.condition}-{args.session}" if args.condition else f"session{args.session}"
    out_dir = HERE / "data" / args.subject / session_dir
    out_dir.mkdir(parents=True, exist_ok=True)

    landmarker = create_landmarker(args.model)
    capture = cv2.VideoCapture(args.camera)
    capture.set(cv2.CAP_PROP_FRAME_WIDTH, 1280)
    capture.set(cv2.CAP_PROP_FRAME_HEIGHT, 720)

    saved = 0
    last_saved = 0.0
    previous_eye = None
    started = time.monotonic()
    print(f"Recording {args.frames} crops to {out_dir}. Look at the camera; press q to stop.")

    try:
        while saved < args.frames:
            ok, frame = capture.read()

            if not ok:
                raise RuntimeError("Could not read from the webcam.")

            timestamp_ms = int((time.monotonic() - started) * 1000)
            detection = detect(landmarker, frame, timestamp_ms)
            status = "no face" if detection.faces == 0 else ("more than one face" if detection.faces > 1 else "ok")

            if detection.landmarks is None:
                previous_eye = None
            else:
                h, w = frame.shape[:2]
                place = placement(detection.landmarks, w, h)
                motion = (
                    math.dist(place.eye_center, previous_eye) / (place.eye_span * w) if previous_eye else 0.0
                )
                previous_eye = place.eye_center
                crop = crop_periocular(frame, detection.landmarks)
                problem = quality_problem(detection, crop, place, motion)

                if args.no_quality_gate:
                    problem = "move closer" if crop is None else ("eyes closed" if detection.blink >= CAPTURE_MAX_BLINK else None)

                if problem:
                    status = problem
                elif time.monotonic() - last_saved >= args.interval:
                    cv2.imwrite(str(out_dir / f"{saved:03d}.png"), (crop * 255).astype(np.uint8))
                    saved += 1
                    last_saved = time.monotonic()

            preview = cv2.flip(frame, 1)
            pose = f" yaw {detection.yaw:+.0f} pitch {detection.pitch:+.0f}" if detection.landmarks is not None else ""
            cv2.putText(preview, f"{saved}/{args.frames} {status}{pose}", (20, 40), cv2.FONT_HERSHEY_SIMPLEX, 1, (0, 200, 0), 2)
            cv2.imshow("record periocular", preview)

            if cv2.waitKey(1) & 0xFF == ord("q"):
                break
    finally:
        capture.release()
        cv2.destroyAllWindows()

    print(f"Saved {saved} crops.")


if __name__ == "__main__":
    main()
