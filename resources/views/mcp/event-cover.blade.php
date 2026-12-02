<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root { color-scheme: light dark; --ink: #1f2a44; --muted: #6b7280; --line: #d6dbe6; --accent: #245ee0; --ok: #1f7a34; --bad: #c0392b; --bg: #ffffff; --tint: #f3f6fd; }
            @media (prefers-color-scheme: dark) { :root { --ink: #e8ecf5; --muted: #9aa3b5; --line: #3a4252; --bg: #1c1f26; --tint: #242a36; } }
            * { box-sizing: border-box; }
            body { margin: 0; padding: 14px; font: 14px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: var(--bg); }
            h1 { font-size: 15px; margin: 0 0 2px; }
            .sub { color: var(--muted); font-size: 12.5px; margin: 0 0 12px; }
            #drop { display: grid; place-items: center; text-align: center; gap: 6px; border: 2px dashed var(--line); border-radius: 12px; min-height: 160px; padding: 14px; cursor: pointer; background: var(--tint); outline: none; }
            #drop.over, #drop:focus-visible { border-color: var(--accent); }
            #drop img { max-width: 100%; max-height: 240px; border-radius: 8px; display: block; }
            .hint { color: var(--muted); font-size: 12.5px; }
            .row { display: flex; gap: 8px; margin-top: 12px; align-items: center; flex-wrap: wrap; }
            button { font: inherit; font-weight: 700; border: 0; border-radius: 8px; padding: 9px 16px; cursor: pointer; background: var(--accent); color: #fff; }
            button.ghost { background: transparent; color: var(--accent); border: 1px solid var(--line); }
            button:disabled { opacity: .5; cursor: default; }
            #status { font-size: 13px; min-height: 18px; }
            #status.ok { color: var(--ok); font-weight: 700; }
            #status.bad { color: var(--bad); }
        </style>
        <script type="module">
        // The longest side the photo is shrunk to, and the JPEG quality: a cover photo, not an archive.
        const MAX_SIDE = 2000;
        const QUALITY = 0.86;

        const $ = (id) => document.getElementById(id);
        let eventId = null;
        let picked = null; // { base64, previewUrl }

        function status(text, kind = '') {
            $('status').textContent = text;
            $('status').className = kind;
        }

        // The event the panel is for: from the tool's arguments, or its answer (event_cover_photo).
        function takeEvent(source) {
            const args = source?.arguments ?? {};
            if (args.event_id) eventId = Number(args.event_id);
            const text = source?.content?.find?.((c) => c.type === 'text')?.text;
            if (text) {
                try {
                    const data = JSON.parse(text);
                    if (data.event_id) eventId = Number(data.event_id);
                    if (data.title) $('title').textContent = 'Cover photo for “' + data.title + '”';
                    if (data.has_cover_photo) $('sub').textContent = 'It already has a cover photo: a new one replaces it.';
                } catch (e) { /* not JSON: keep what we have */ }
            }
            $('save').disabled = !(eventId && picked);
        }

        async function shrink(file) {
            if (!file || !file.type.startsWith('image/')) throw new Error('That is not a photo. Choose a JPG, PNG or WebP image.');
            const bitmap = await createImageBitmap(file);
            const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * scale);
            canvas.height = Math.round(bitmap.height * scale);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITY));
            const dataUrl = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result);
                reader.onerror = reject;
                reader.readAsDataURL(blob);
            });
            // The preview is the data: URL itself (a sandboxed box may not allow blob: images).
            return { base64: String(dataUrl).split(',')[1], previewUrl: String(dataUrl) };
        }

        async function choose(file) {
            status('');
            try {
                picked = await shrink(file);
                $('drop').innerHTML = '<img alt="" src="' + picked.previewUrl + '">';
                $('save').disabled = !eventId;
                if (!eventId) status('Waiting for the event…');
            } catch (e) {
                picked = null;
                $('save').disabled = true;
                status(e.message || 'That photo could not be read.', 'bad');
            }
        }

        createMcpApp(async (app) => {
            app.onToolInput((params) => takeEvent(params));
            app.onToolResult((params) => takeEvent(params));
            app.autoResize?.();

            $('drop').addEventListener('click', () => $('file').click());
            $('drop').addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); $('file').click(); } });
            $('file').addEventListener('change', (e) => choose(e.target.files?.[0]));
            $('drop').addEventListener('dragover', (e) => { e.preventDefault(); $('drop').classList.add('over'); });
            $('drop').addEventListener('dragleave', () => $('drop').classList.remove('over'));
            $('drop').addEventListener('drop', (e) => { e.preventDefault(); $('drop').classList.remove('over'); choose(e.dataTransfer?.files?.[0]); });
            document.addEventListener('paste', (e) => {
                const item = [...(e.clipboardData?.items ?? [])].find((i) => i.type.startsWith('image/'));
                if (item) choose(item.getAsFile());
            });

            $('save').addEventListener('click', async () => {
                if (!eventId || !picked) return;
                $('save').disabled = true;
                status('Saving…');
                try {
                    const result = await app.callServerTool('event_cover_from_app', { event_id: eventId, image: picked.base64 });
                    const text = result?.content?.find?.((c) => c.type === 'text')?.text ?? '';
                    if (result?.isError) {
                        status(text || 'The photo could not be saved.', 'bad');
                        $('save').disabled = false;
                        return;
                    }
                    status('Saved. This photo is now the event’s cover.', 'ok');
                    $('again').hidden = false;
                } catch (e) {
                    status('The photo could not be sent. Try again, or use the dashboard link Claude gave.', 'bad');
                    $('save').disabled = false;
                }
            });

            $('again').addEventListener('click', () => {
                picked = null;
                $('drop').innerHTML = '<strong>Choose a photo</strong><span class="hint">or drop it here, or paste it (Ctrl/⌘+V)</span>';
                $('again').hidden = true;
                $('save').disabled = true;
                status('');
            });
        });
        </script>
    </x-slot:head>

    <h1 id="title">Add a cover photo</h1>
    <p class="sub" id="sub">An event has one photo, its cover. JPG, PNG or WebP.</p>
    <div id="drop" tabindex="0" role="button" aria-label="Choose, drop or paste the cover photo">
        <strong>Choose a photo</strong>
        <span class="hint">or drop it here, or paste it (Ctrl/⌘+V)</span>
    </div>
    <input id="file" type="file" accept="image/jpeg,image/png,image/webp" hidden>
    <div class="row">
        <button id="save" disabled>Save as cover</button>
        <button id="again" class="ghost" hidden>Choose another</button>
        <span id="status" role="status"></span>
    </div>
</x-mcp::app>
