"""Shared eye-region crop for the research scripts.

The geometry MUST match resources/js/periocular/config.js (crop section) and camera.js,
so crops recorded here look exactly like the ones the website makes in the browser.
"""

from __future__ import annotations

import math
from dataclasses import dataclass
from pathlib import Path

import cv2
import mediapipe as mp
import numpy as np

# Same values as PERIOCULAR_CONFIG.crop in config.js.
CROP_WIDTH = 96
CROP_HEIGHT = 48
CROP_SPAN_FACTOR = 1.6
CROP_UPWARD_SHIFT = 0.12

# Same values as camera.js.
RIGHT_EYE_OUTER = 33
LEFT_EYE_OUTER = 263
FOREHEAD = 10
CHIN = 152
NOSE_TIP = 1
MIN_EYE_DISTANCE_PX = 60

# Same values as PERIOCULAR_CONFIG.capture.maxBlinkScore and PERIOCULAR_CONFIG.quality in config.js.
CAPTURE_MAX_BLINK = 0.3
QUALITY_MAX_YAW_DEG = 20
QUALITY_MAX_PITCH_DEG = 20
QUALITY_MIN_BRIGHTNESS = 0.12
QUALITY_MAX_BRIGHTNESS = 0.92
QUALITY_MAX_LIGHT_IMBALANCE = 0.4
QUALITY_MAX_MOTION = 0.04
GUIDE_CENTER_X, GUIDE_CENTER_Y, GUIDE_MAX_OFFSET = 0.5, 0.5, 0.12
GUIDE_MIN_EYE_SPAN, GUIDE_MAX_EYE_SPAN = 0.1, 0.3

FACE_MODEL_URL = (
    "https://storage.googleapis.com/mediapipe-models/face_landmarker/"
    "face_landmarker/float16/1/face_landmarker.task"
)


@dataclass
class Detection:
    faces: int
    landmarks: list | None
    blink: float
    yaw: float = 0.0
    pitch: float = 0.0


def head_pose(landmarks, width: int, height: int) -> tuple[float, float]:
    """(yaw, pitch) in degrees from landmark depth. Same formula as headPose() in camera.js."""
    right, left = landmarks[RIGHT_EYE_OUTER], landmarks[LEFT_EYE_OUTER]
    top, chin = landmarks[FOREHEAD], landmarks[CHIN]
    yaw = math.degrees(math.atan2(left.z - right.z, left.x - right.x))
    pitch = math.degrees(math.atan2(chin.z - top.z, (chin.y - top.y) * height / width))
    return yaw, pitch


@dataclass
class Placement:
    eye_span: float  # outer eye-corner distance / frame width
    offset_x: float  # nose tip offset from the guide centre, fraction of the frame
    offset_y: float
    eye_center: tuple[float, float]  # pixels


def placement(landmarks, width: int, height: int) -> Placement:
    """Where the face sits relative to the oval guide. Same as EyeCamera.placement() in camera.js."""
    a, b, nose = landmarks[RIGHT_EYE_OUTER], landmarks[LEFT_EYE_OUTER], landmarks[NOSE_TIP]
    return Placement(
        eye_span=math.hypot((b.x - a.x) * width, (b.y - a.y) * height) / width,
        offset_x=nose.x - GUIDE_CENTER_X,
        offset_y=nose.y - GUIDE_CENTER_Y,
        eye_center=((a.x + b.x) / 2 * width, (a.y + b.y) / 2 * height),
    )


def sharpness(crop: np.ndarray) -> float:
    """Variance of the 4-neighbour Laplacian over interior pixels. Same as sharpness() in quality.js."""
    c = crop.astype(np.float64)
    laplacian = 4 * c[1:-1, 1:-1] - c[1:-1, :-2] - c[1:-1, 2:] - c[:-2, 1:-1] - c[2:, 1:-1]
    return float(laplacian.var())


def light_imbalance(crop: np.ndarray) -> float:
    """|left - right| / (left + right) of the two crop halves. Same as lightImbalance() in quality.js."""
    half = crop.shape[1] // 2
    left, right = float(crop[:, :half].sum()), float(crop[:, crop.shape[1] - half :].sum())
    return 0.0 if left + right == 0 else abs(left - right) / (left + right)


def quality_problem(detection: Detection, crop: np.ndarray | None, place: Placement, motion: float) -> str | None:
    """Why a frame would be skipped by the website (captureEyeCrops in camera.js), or None.

    The website additionally collects 1.5x the frames it needs and keeps the sharpest.
    """
    if place.eye_span < GUIDE_MIN_EYE_SPAN:
        return "move closer"
    if place.eye_span > GUIDE_MAX_EYE_SPAN:
        return "move back"
    if abs(place.offset_x) > GUIDE_MAX_OFFSET or abs(place.offset_y) > GUIDE_MAX_OFFSET:
        return "centre your face"
    if detection.blink >= CAPTURE_MAX_BLINK:
        return "eyes closed"
    if abs(detection.yaw) > QUALITY_MAX_YAW_DEG or abs(detection.pitch) > QUALITY_MAX_PITCH_DEG:
        return "face the camera"
    if motion > QUALITY_MAX_MOTION:
        return "hold still"
    if crop is None:
        return "move closer"
    if not QUALITY_MIN_BRIGHTNESS <= float(crop.mean()) <= QUALITY_MAX_BRIGHTNESS:
        return "too dark" if crop.mean() < QUALITY_MIN_BRIGHTNESS else "too bright"
    if light_imbalance(crop) > QUALITY_MAX_LIGHT_IMBALANCE:
        return "light from one side"
    return None


def create_landmarker(model_path: Path):
    """Face Landmarker in VIDEO mode, with blendshapes for the blink score."""
    if not model_path.exists():
        raise FileNotFoundError(
            f"{model_path} not found. Download it from {FACE_MODEL_URL}"
        )

    options = mp.tasks.vision.FaceLandmarkerOptions(
        base_options=mp.tasks.BaseOptions(model_asset_path=str(model_path)),
        running_mode=mp.tasks.vision.RunningMode.VIDEO,
        num_faces=2,
        output_face_blendshapes=True,
    )
    return mp.tasks.vision.FaceLandmarker.create_from_options(options)


def detect(landmarker, frame_bgr: np.ndarray, timestamp_ms: int) -> Detection:
    rgb = cv2.cvtColor(frame_bgr, cv2.COLOR_BGR2RGB)
    result = landmarker.detect_for_video(
        mp.Image(image_format=mp.ImageFormat.SRGB, data=rgb), timestamp_ms
    )
    faces = len(result.face_landmarks)

    if faces != 1:
        return Detection(faces, None, 0.0)

    scores = {c.category_name: c.score for c in result.face_blendshapes[0]}
    blink = max(scores.get("eyeBlinkLeft", 0.0), scores.get("eyeBlinkRight", 0.0))
    landmarks = result.face_landmarks[0]
    yaw, pitch = head_pose(landmarks, frame_bgr.shape[1], frame_bgr.shape[0])
    return Detection(faces, landmarks, blink, yaw, pitch)


def crop_periocular(frame_bgr: np.ndarray, landmarks) -> np.ndarray | None:
    """Rotated, scaled grayscale eye-region crop (CROP_HEIGHT x CROP_WIDTH, float32 in [0, 1])."""
    h, w = frame_bgr.shape[:2]
    a, b = landmarks[RIGHT_EYE_OUTER], landmarks[LEFT_EYE_OUTER]
    ax, ay, bx, by = a.x * w, a.y * h, b.x * w, b.y * h
    distance = math.hypot(bx - ax, by - ay)

    if distance < MIN_EYE_DISTANCE_PX:
        return None

    angle = math.atan2(by - ay, bx - ax)
    cx = (ax + bx) / 2 + math.sin(angle) * CROP_UPWARD_SHIFT * distance
    cy = (ay + by) / 2 - math.cos(angle) * CROP_UPWARD_SHIFT * distance
    scale = CROP_WIDTH / (CROP_SPAN_FACTOR * distance)

    # Same transform as the canvas in camera.js: move centre to origin, un-rotate, scale, recentre.
    matrix = cv2.getRotationMatrix2D((cx, cy), math.degrees(angle), scale)
    matrix[0, 2] += CROP_WIDTH / 2 - cx
    matrix[1, 2] += CROP_HEIGHT / 2 - cy
    warped = cv2.warpAffine(frame_bgr, matrix, (CROP_WIDTH, CROP_HEIGHT), flags=cv2.INTER_LINEAR)

    # Same luminance weights as camera.js.
    b_, g_, r_ = warped[..., 0], warped[..., 1], warped[..., 2]
    return ((0.299 * r_ + 0.587 * g_ + 0.114 * b_) / 255.0).astype(np.float32)
