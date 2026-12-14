<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root { color-scheme: light dark; --ink: #1f2a44; --muted: #6b7280; --line: #d6dbe6; --accent: #245ee0; --ok: #1f7a34; --bad: #c0392b; --bg: #ffffff; --tint: #f0f2f7; }
            @media (prefers-color-scheme: dark) { :root { --ink: #e8ecf5; --muted: #9aa3b5; --line: #3a4252; --bg: #1c1f26; --tint: #2a303c; } }
            * { box-sizing: border-box; }
            body { margin: 0; padding: 14px; font: 14px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: var(--bg); }

            /* The header: who the reply is to, as a messenger shows it. */
            .head { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; }
            .titles { min-width: 0; }
            h1 { font-size: 15px; margin: 0; line-height: 1.25; overflow-wrap: anywhere; }
            .sub { color: var(--muted); font-size: 12.5px; margin: 0; overflow-wrap: anywhere; }

            /* A picture, or the person's initials while it loads, when it fails and when they have none. */
            .avatar { position: relative; flex: none; width: 28px; height: 28px; border-radius: 50%; overflow: hidden; display: grid; place-items: center; color: #fff; font-size: 11px; font-weight: 700; letter-spacing: .02em; user-select: none; }
            .avatar.big { width: 40px; height: 40px; font-size: 14px; }
            .avatar img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }

            /* The conversation: theirs on the left with their picture at the end of each run, yours on the right in the accent colour. */
            #thread { display: grid; gap: 2px; margin: 0 0 12px; }
            .row { display: flex; align-items: flex-end; gap: 8px; margin-top: 2px; }
            .row.mine { justify-content: flex-end; }
            .row .spacer { flex: none; width: 28px; }
            .col { display: flex; flex-direction: column; max-width: min(78%, 520px); min-width: 0; }
            .row.mine .col { align-items: flex-end; }
            .bubble { padding: 7px 12px; border-radius: 18px; background: var(--tint); white-space: pre-wrap; overflow-wrap: anywhere; }
            .row.mine .bubble { background: var(--accent); color: #fff; }
            .stamp { color: var(--muted); font-size: 11.5px; margin: 2px 6px 6px; }
            .gap { color: var(--muted); font-size: 12.5px; }

            label { display: block; font-weight: 700; font-size: 12.5px; margin: 0 0 4px; }
            textarea { width: 100%; min-height: 110px; resize: vertical; font: inherit; color: var(--ink); background: var(--bg); border: 1px solid var(--line); border-radius: 14px; padding: 9px 12px; }
            textarea:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
            textarea:disabled { opacity: .7; }
            .count { color: var(--muted); font-size: 12px; text-align: right; margin-top: 2px; }
            .count.over { color: var(--bad); font-weight: 700; }
            .row-buttons { display: flex; gap: 8px; margin-top: 10px; align-items: center; flex-wrap: wrap; }
            button { font: inherit; font-weight: 700; border: 0; border-radius: 999px; padding: 9px 20px; cursor: pointer; background: var(--accent); color: #fff; }
            button.ghost { background: transparent; color: var(--accent); border: 1px solid var(--line); }
            button:disabled { opacity: .5; cursor: default; }
            #status { font-size: 13px; min-height: 18px; flex: 1 1 100%; }
            #status.ok { color: var(--ok); font-weight: 700; }
            #status.bad { color: var(--bad); }
            #status.note { color: var(--ink); }
            [hidden] { display: none !important; }
        </style>
        <script type="module">
        const MAX = 1000;
        const $ = (id) => document.getElementById(id);
        const COLORS = ['#245ee0', '#7b3fe4', '#0d8a72', '#c2410c', '#be185d', '#0369a1', '#4d7c0f', '#a16207'];

        let app = null;
        let draft = null;      // the reply's id (from the tool's answer)
        let version = null;    // the version of the thread the box was last shown
        let client = null;     // the other person's first name, as the tool gave it
        let withId = null;     // the person the reply is to (their user id), as the tool gave it
        let listing = null;
        let kind = 'inquiry';
        let messages = [];
        // Everyone in the picture (the person the reply is to, and whoever else wrote one of the messages: an admin who joined the thread
        // writes as themselves), by user id. Filled by the box's own call and never by the model's answer.
        let people = new Map();
        let busy = false;
        let finished = false;

        function status(text, kind = '') {
            $('status').textContent = text;
            $('status').className = kind;
        }

        // Who wrote a message, for its picture and its name: the person it is to, someone else who is in the thread, or the assistant.
        function senderOf(m) {
            if (m.assistant) return { key: 'assistant', name: 'Filipino Homes', avatar: null };
            const known = people.get(m.by);
            if (known) return { key: String(m.by), name: known.name, avatar: known.avatar };
            if (m.by !== undefined && m.by === withId) return { key: String(m.by), name: client, avatar: null };
            return { key: String(m.by ?? 'someone'), name: client && withId === null ? client : null, avatar: null };
        }

        // The person the reply is to, for the header.
        function headerPerson() {
            const known = people.get(withId);
            return { name: (known && known.name) || client || 'the client', avatar: known ? known.avatar : null };
        }

        function initials(name) {
            const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
            if (!parts.length) return '?';
            return (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
        }

        function tint(name) {
            let h = 0;
            for (const c of String(name || '')) h = (h * 31 + c.charCodeAt(0)) >>> 0;
            return COLORS[h % COLORS.length];
        }

        // The person's picture over their initials: if it does not load (a host the page may not reach, a picture that is gone) the initials stay.
        function avatar(name, url, big) {
            const el = document.createElement('div');
            el.className = 'avatar' + (big ? ' big' : '');
            el.style.background = tint(name);
            el.textContent = initials(name);
            if (url) {
                const img = document.createElement('img');
                img.alt = '';
                img.referrerPolicy = 'no-referrer';
                img.onerror = () => img.remove();
                img.src = url;
                el.append(img);
            }
            return el;
        }

        // "Apr 14, 11:27 AM" in Manila time (a year is added for another year), not the address-like stamp the server writes.
        function when(iso) {
            if (!iso) return '';
            const d = new Date(iso);
            if (isNaN(d.getTime())) return '';
            try {
                const opts = { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' };
                if (d.getFullYear() !== new Date().getFullYear()) opts.year = 'numeric';
                return d.toLocaleString('en-PH', opts);
            } catch (e) {
                return '';
            }
        }

        function drawHead() {
            const who = headerPerson();
            $('title').textContent = who.name;
            $('sub').textContent = listing ? 'About ' + listing : (kind === 'message' ? 'Direct message' : '');
            $('headAvatar').replaceChildren(avatar(who.name, who.avatar, true));
            $('headAvatar').hidden = false;
        }

        // Everything that came from somebody else is put in with textContent, never as markup. A run is the messages in a row from the same
        // writer: their picture is beside the last one, with their name and the time under it, as a messenger does.
        function drawThread() {
            const box = $('thread');
            box.replaceChildren();
            if (!messages || !messages.length) {
                const none = document.createElement('div');
                none.className = 'gap';
                none.textContent = 'No messages to show.';
                box.append(none);
                return;
            }
            const sameWriter = (a, b) => a.from === b.from && (a.from !== 'client' || senderOf(a).key === senderOf(b).key);
            messages.forEach((m, i) => {
                const mine = m.from !== 'client';
                const next = messages[i + 1];
                const endOfRun = !next || !sameWriter(m, next);
                const sender = mine ? null : senderOf(m);

                const row = document.createElement('div');
                row.className = 'row ' + (mine ? 'mine' : 'theirs');
                if (!mine) {
                    if (endOfRun) {
                        row.append(avatar(sender.name, sender.avatar, false));
                    } else {
                        const spacer = document.createElement('div');
                        spacer.className = 'spacer';
                        row.append(spacer);
                    }
                }

                const col = document.createElement('div');
                col.className = 'col';
                const bubble = document.createElement('div');
                bubble.className = 'bubble';
                bubble.textContent = m.text || '(no text)';
                col.append(bubble);

                if (endOfRun) {
                    const stamp = document.createElement('div');
                    stamp.className = 'stamp';
                    const label = mine ? 'You' : (sender.name === 'Former member' ? sender.name : String(sender.name || 'Someone').split(/\s+/)[0]);
                    stamp.textContent = label + (m.at ? ' · ' + when(m.at) : '');
                    col.append(stamp);
                }

                row.append(col);
                box.append(row);
            });
        }

        function counter() {
            const n = [...$('reply').value].length;
            $('count').textContent = n + ' / ' + MAX;
            $('count').className = 'count' + (n > MAX ? ' over' : '');
            $('send').disabled = finished || busy || n === 0 || n > MAX;
        }

        function lock(done) {
            finished = true;
            $('reply').disabled = true;
            $('send').hidden = true;
            $('drop').hidden = true;
            if (done) status(done.text, done.kind);
        }

        function parse(result) {
            const text = result?.content?.find?.((c) => c.type === 'text')?.text ?? '';
            try { return { data: JSON.parse(text), text }; } catch (e) { return { data: null, text }; }
        }

        // The reply as the tool answered it: nothing is shown as sendable unless the answer says the box can be used.
        function take(source) {
            const { data } = parse(source);
            if (!data) return;
            if (data.shown === false) {
                $('title').textContent = data.title || 'Reply';
                $('sub').textContent = 'This reply is opened on the website.';
                $('headAvatar').hidden = true;
                $('thread').replaceChildren();
                $('editor').hidden = true;
                $('send').hidden = true;
                $('drop').hidden = true;
                if (data.open_this_link_to_see_the_reply) {
                    $('site').hidden = false;
                    $('site').onclick = () => app.openLink(data.open_this_link_to_see_the_reply);
                }
                status('It holds a number or an address, so it is not shown here. Open it on the website to read it and send it.', 'note');
                return;
            }
            if (!data.draft || finished) return;
            const first = draft === null;
            draft = data.draft;
            version = data.version;
            client = data.client || null;
            withId = data.with ?? null;
            listing = data.listing || null;
            kind = data.kind || 'inquiry';
            messages = data.messages || [];
            drawHead();
            drawThread();
            if ($('reply').value === '') $('reply').value = data.reply || '';
            counter();
            app?.autoResize?.();
            if (first) loadPeople();
        }

        // Who is in the picture (the person the reply is to and whoever else wrote a message: names and pictures) comes through the box's own
        // call, so it goes to this box and not to the AI.
        async function loadPeople() {
            if (!draft || !app) return;
            try {
                const result = await app.callServerTool('inquiry_reply_from_app', { draft, decision: 'people' });
                const { data } = parse(result);
                if (result?.isError || !data || data.state !== 'people' || !Array.isArray(data.people)) return;
                people = new Map(data.people.map((p) => [p.id, { name: p.name || null, avatar: p.avatar || null }]));
                if (data.header !== undefined) withId = data.header;
                drawHead();
                drawThread();
                app?.autoResize?.();
            } catch (e) { /* the initials stay */ }
        }

        async function press(decision) {
            if (busy || finished || !draft) return;
            busy = true;
            $('send').disabled = true;
            $('drop').disabled = true;
            status(decision === 'send' ? 'Sending…' : '');
            try {
                const args = { draft, decision };
                if (decision === 'send') { args.text = $('reply').value; args.version = version; }
                const result = await app.callServerTool('inquiry_reply_from_app', args);
                const { data, text } = parse(result);
                if (result?.isError || !data) {
                    status(text || 'That did not work. Try again.', 'bad');
                    busy = false;
                    $('drop').disabled = false;
                    counter();
                    return;
                }
                if (data.state === 'sent') {
                    // What was sent joins the conversation as the person's own bubble, as a messenger would show it.
                    messages = [...messages, { from: 'agent', at: new Date().toISOString(), text: $('reply').value.trim() }];
                    drawThread();
                    lock({ text: '✓ Sent' + (data.sent_at ? ' · ' + data.sent_at : ''), kind: 'ok' });
                    tell('The person pressed Send: the reply to ' + headerPerson().name + (listing ? ' about ' + listing : '') + ' was sent.');
                } else if (data.state === 'dropped') {
                    lock({ text: 'Not sent. The reply was dropped.', kind: 'note' });
                    tell('The person dropped the reply to ' + headerPerson().name + (listing ? ' about ' + listing : '') + ': it was not sent.');
                } else if (data.state === 'changed') {
                    version = data.version;
                    messages = data.messages || messages;
                    drawThread();
                    status(data.message || 'The conversation has changed. Read the latest messages, then press Send again.', 'bad');
                    app?.autoResize?.();
                    loadPeople();
                } else if (data.state === 'busy') {
                    status(data.message || 'It is being sent.', 'note');
                } else {
                    lock({ text: data.message || 'This reply cannot be sent any more.', kind: 'note' });
                }
            } catch (e) {
                status('That could not be reached. Try again, or use the link Claude gave.', 'bad');
            } finally {
                busy = false;
                $('drop').disabled = false;
                counter();
            }
        }

        // Lets Claude know what the person decided, so it can go on with the next one. Best effort: not every host takes it.
        async function tell(sentence) {
            try { await app.updateModelContext({ content: [{ type: 'text', text: sentence }] }); } catch (e) { /* they can say it in the chat */ }
        }

        createMcpApp(async (mcp) => {
            app = mcp;
            app.onToolResult((params) => take(params));
            app.autoResize?.();
            $('reply').addEventListener('input', counter);
            $('send').addEventListener('click', () => press('send'));
            $('drop').addEventListener('click', () => press('drop'));
        });
        </script>
    </x-slot:head>

    <div class="head">
        <div id="headAvatar" hidden></div>
        <div class="titles">
            <h1 id="title">Reply</h1>
            <p class="sub" id="sub">Check the reply, change it if you want, then press Send.</p>
        </div>
    </div>
    <div id="thread" aria-label="The conversation so far"><span class="gap">Loading the conversation…</span></div>
    <div id="editor">
        <label for="reply">Your reply</label>
        <textarea id="reply" maxlength="2000" aria-describedby="count"></textarea>
        <div class="count" id="count">0 / 1000</div>
    </div>
    <div class="row-buttons">
        <button id="send" disabled>Send</button>
        <button id="drop" class="ghost">Don't send</button>
        <button id="site" class="ghost" hidden>Open on the website</button>
        <span id="status" role="status" aria-live="polite"></span>
    </div>
</x-mcp::app>
