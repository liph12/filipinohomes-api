"""Find the face in every agent's profile photo, for agents:import-avatar-focus.

Run offline (not on the servers): it downloads each photo, finds faces with OpenCV's YuNet detector and writes
database/data/agent-avatar-focus.json, one row per photo with a face:

    {"agent_id": 13005, "src": "<photo URL>", "x": 0.28, "y": 0.23, "w": 0.15, "ar": 1.0}

x, y = centre of the face (or of a group of faces of about the same size, e.g. a couple) as fractions of the image,
w = width of that face or group as a fraction of the image width, ar = image width / height. The cards zoom the
photo so the face fills about a third of the circle.

Input: a JSON list of [agent_id, name, photo_url, ...] (see README.md for how to make it). A previous output can be
passed with --cache so unchanged photos are not downloaded again.

    pip install opencv-python-headless numpy
    curl -L -o yunet.onnx https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx
    python3 scan.py agents.json --model yunet.onnx --out ../../database/data/agent-avatar-focus.json
"""

import argparse
import concurrent.futures as cf
import json
import sys
import threading
import urllib.request

import cv2
import numpy as np

MAX_SIDE = 960  # detect on an image no larger than this; the boxes are fractions, so the size does not matter
MIN_FACE = 0.04  # a "face" smaller than 4% of the width is noise (or a face printed on a poster)
GROUP = 0.6  # other faces at least this size of the largest are kept in the frame (couples, teams)

_local = threading.local()


def detector(model: str):
    if not hasattr(_local, "d"):
        _local.d = cv2.FaceDetectorYN.create(model, "", (320, 320), 0.6, 0.3, 5000)
    return _local.d


def fetch(url: str) -> bytes:
    req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (FilipinoHomes avatar scan)"})
    with urllib.request.urlopen(req, timeout=25) as res:
        return res.read(15_000_000)


def measure(url: str, model: str):
    """{"x", "y", "w", "ar"} for the photo, or a reason string when there is nothing usable."""
    try:
        img = cv2.imdecode(np.frombuffer(fetch(url), np.uint8), cv2.IMREAD_COLOR)
    except Exception:
        return "broken image"
    if img is None:
        return "broken image"

    h, w = img.shape[:2]
    scale = min(1.0, MAX_SIDE / max(h, w))
    small = cv2.resize(img, (int(w * scale), int(h * scale))) if scale < 1 else img
    sh, sw = small.shape[:2]
    d = detector(model)
    d.setInputSize((sw, sh))
    _, faces = d.detect(small)
    if faces is None or len(faces) == 0:
        return "no face found"

    faces = sorted(faces, key=lambda f: -f[2] * f[3])
    if faces[0][2] / sw < MIN_FACE:
        return "no face found"
    kept = [f for f in faces if f[2] >= GROUP * faces[0][2]]
    left = min(f[0] for f in kept)
    top = min(f[1] for f in kept)
    right = max(f[0] + f[2] for f in kept)
    bottom = max(f[1] + f[3] for f in kept)

    return {
        "x": round(float((left + right) / 2 / sw), 4),
        "y": round(float((top + bottom) / 2 / sh), 4),
        "w": round(float((right - left) / sw), 4),
        "ar": round(w / h, 4),
    }


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("agents", help="JSON list of [agent_id, name, photo_url, ...]")
    ap.add_argument("--model", required=True, help="path to the YuNet .onnx model")
    ap.add_argument("--out", required=True)
    ap.add_argument("--cache", help="an earlier output; its photos are not measured again")
    ap.add_argument("--report", help="also write every photo's outcome (for the manual worklist)")
    args = ap.parse_args()

    agents = [a for a in json.load(open(args.agents)) if a[2]]
    cache = {}
    if args.cache:
        for row in json.load(open(args.cache)):
            cache[row["src"]] = {k: row[k] for k in ("x", "y", "w", "ar")}

    def work(a):
        agent_id, name, url = a[0], a[1], a[2]
        return agent_id, name, url, cache.get(url) or measure(url, args.model)

    rows, report = [], []
    with cf.ThreadPoolExecutor(12) as pool:
        for i, (agent_id, name, url, got) in enumerate(pool.map(work, agents)):
            if isinstance(got, dict):
                rows.append({"agent_id": agent_id, "src": url, **got})
            report.append({"agent_id": agent_id, "name": name, "src": url, "result": got})
            if i % 200 == 0:
                print(i, file=sys.stderr)

    rows.sort(key=lambda r: r["agent_id"])
    with open(args.out, "w") as f:
        json.dump(rows, f, separators=(",", ":"))
        f.write("\n")
    if args.report:
        json.dump(report, open(args.report, "w"), ensure_ascii=False)
    print(f"photos {len(agents)}, faces {len(rows)}, from cache {sum(1 for a in agents if a[2] in cache)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
