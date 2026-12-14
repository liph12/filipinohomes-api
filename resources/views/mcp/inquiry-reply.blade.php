<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root { color-scheme: light dark; --ink: #1f2a44; --muted: #6b7280; --line: #d6dbe6; --accent: #245ee0; --ok: #1f7a34; --bad: #c0392b; --bg: #ffffff; --tint: #f3f6fd; --mine: #e8f0ff; }
            @media (prefers-color-scheme: dark) { :root { --ink: #e8ecf5; --muted: #9aa3b5; --line: #3a4252; --bg: #1c1f26; --tint: #242a36; --mine: #1f2f52; } }
            * { box-sizing: border-box; }
            body { margin: 0; padding: 14px; font: 14px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: var(--bg); }
            h1 { font-size: 15px; margin: 0 0 2px; }
            .sub { color: var(--muted); font-size: 12.5px; margin: 0 0 10px; }
            #thread { display: grid; gap: 6px; margin: 0 0 10px; }
            .msg { border: 1px solid var(--line); border-radius: 10px; padding: 7px 10px; background: var(--tint); max-width: 92%; }
            .msg.mine { background: var(--mine); justify-self: end; }
            .who { color: var(--muted); font-size: 11.5px; margin-bottom: 1px; }
            .words { white-space: pre-wrap; overflow-wrap: anywhere; }
            .gap { color: var(--muted); font-size: 12.5px; }
            label { display: block; font-weight: 700; font-size: 12.5px; margin: 0 0 4px; }
            textarea { width: 100%; min-height: 120px; resize: vertical; font: inherit; color: var(--ink); background: var(--bg); border: 1px solid var(--line); border-radius: 10px; padding: 9px 10px; }
            textarea:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
            textarea:disabled { opacity: .7; }
            .count { color: var(--muted); font-size: 12px; text-align: right; margin-top: 2px; }
            .count.over { color: var(--bad); font-weight: 700; }
            .row { display: flex; gap: 8px; margin-top: 10px; align-items: center; flex-wrap: wrap; }
            button { font: inherit; font-weight: 700; border: 0; border-radius: 8px; padding: 9px 18px; cursor: pointer; background: var(--accent); color: #fff; }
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

        let app = null;
        let draft = null;      // the reply's id (from the tool's answer)
        let version = null;    // the version of the thread the box was last shown
        let client = null;
        let listing = null;
        let busy = false;
        let finished = false;

        function status(text, kind = '') {
            $('status').textContent = text;
            $('status').className = kind;
        }

        // Everything that came from somebody else is put in with textContent, never as markup.
        function drawThread(messages) {
            const box = $('thread');
            box.replaceChildren();
            if (!messages || !messages.length) {
                const none = document.createElement('div');
                none.className = 'gap';
                none.textContent = 'No messages to show.';
                box.append(none);
                return;
            }
            for (const m of messages) {
                const item = document.createElement('div');
                item.className = 'msg' + (m.from === 'client' ? '' : ' mine');
                const who = document.createElement('div');
                who.className = 'who';
                who.textContent = (m.from === 'client' ? (client || 'Client') : m.from === 'agent' ? 'You' : 'Filipino Homes') + (m.at ? ' · ' + m.at : '');
                const words = document.createElement('div');
                words.className = 'words';
                words.textContent = m.text || '(no text)';
                item.append(who, words);
                box.append(item);
            }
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
            draft = data.draft;
            version = data.version;
            client = data.client || null;
            listing = data.listing || null;
            $('title').textContent = 'Reply to ' + (client || 'the client');
            $('sub').textContent = listing ? 'About ' + listing : (data.kind === 'message' ? 'Direct message' : '');
            drawThread(data.messages);
            if ($('reply').value === '') $('reply').value = data.reply || '';
            counter();
            app?.autoResize?.();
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
                    lock({ text: '✓ Sent' + (data.sent_at ? ' · ' + data.sent_at : ''), kind: 'ok' });
                    tell('The agent pressed Send: the reply to ' + (client || 'the client') + (listing ? ' about ' + listing : '') + ' was sent.');
                } else if (data.state === 'dropped') {
                    lock({ text: 'Not sent. The reply was dropped.', kind: 'note' });
                    tell('The agent dropped the reply to ' + (client || 'the client') + (listing ? ' about ' + listing : '') + ': it was not sent.');
                } else if (data.state === 'changed') {
                    version = data.version;
                    drawThread(data.messages);
                    status(data.message || 'The conversation has changed. Read the latest messages, then press Send again.', 'bad');
                    app?.autoResize?.();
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

        // Lets Claude know what the agent decided, so it can go on with the next inquiry. Best effort: not every host takes it.
        async function tell(sentence) {
            try { await app.updateModelContext({ content: [{ type: 'text', text: sentence }] }); } catch (e) { /* the agent can say it in the chat */ }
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

    <h1 id="title">Reply</h1>
    <p class="sub" id="sub">Check the reply, change it if you want, then press Send.</p>
    <div id="thread" aria-label="The conversation so far"><span class="gap">Loading the conversation…</span></div>
    <div id="editor">
        <label for="reply">Your reply</label>
        <textarea id="reply" maxlength="2000" aria-describedby="count"></textarea>
        <div class="count" id="count">0 / 1000</div>
    </div>
    <div class="row">
        <button id="send" disabled>Send</button>
        <button id="drop" class="ghost">Don't send</button>
        <button id="site" class="ghost" hidden>Open on the website</button>
        <span id="status" role="status" aria-live="polite"></span>
    </div>
</x-mcp::app>
