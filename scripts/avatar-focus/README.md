# Avatar focus scan

Finds the face in every agent's profile photo so the public cards can show head and shoulders even when the photo is
a small full-length shot. The result is `database/data/agent-avatar-focus.json`, stored in `agents.avatar_focus` by
`php artisan agents:import-avatar-focus`.

Run it on a laptop, not on the servers (it downloads every photo).

```sh
cd scripts/avatar-focus
node fetch-agents.mjs agents.json                 # every active agent and the photo URL the API emits
python3 -m venv venv && venv/bin/pip install opencv-python-headless numpy
curl -L -o yunet.onnx https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx
venv/bin/python scan.py agents.json --model yunet.onnx \
  --cache ../../database/data/agent-avatar-focus.json \
  --out ../../database/data/agent-avatar-focus.json
```

`--cache` skips photos already measured, so a re-run only downloads new photos. `agents.json`, `venv/` and
`yunet.onnx` are not committed.

Then, on the server: `php artisan agents:import-avatar-focus` (report), then the same with `--force`.

A row is stored only while the agent still has the photo it was measured on. When an agent uploads a new photo, the
API stops sending the old position by itself (`AgentResource::focusFor`); the card then falls back to the plain crop
until the next scan.

Photos with no face found (logos, broken links) are not in the file; those agents need a new photo.
