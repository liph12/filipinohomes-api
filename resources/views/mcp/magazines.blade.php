<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root {
                color-scheme: light dark;
                --bg: var(--color-background-primary, light-dark(#ffffff, #1c1f26));
                --card: var(--color-background-secondary, light-dark(#f5f7fb, #242a36));
                --ink: var(--color-text-primary, light-dark(#1f2a44, #e8ecf5));
                --muted: var(--color-text-secondary, light-dark(#6b7280, #9aa3b5));
                --line: var(--color-border-primary, light-dark(#dfe3ec, #3a4252));
                --accent: #245ee0;
            }
            * { box-sizing: border-box; }
            [hidden] { display: none !important; }
            body { margin: 0; padding: 12px; font: 14px/1.45 var(--font-sans, system-ui, -apple-system, "Segoe UI", sans-serif); color: var(--ink); background: var(--bg); }
            h2 { font-size: 13px; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 4px 0 8px; }
            .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 12px; }
            .issue { display: flex; flex-direction: column; gap: 6px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 8px; cursor: pointer; text-align: left; font: inherit; color: inherit; }
            .issue:hover, .issue:focus-visible { border-color: var(--accent); outline: none; }
            .cover { width: 100%; aspect-ratio: 3 / 4; object-fit: cover; border-radius: 8px; background: var(--line); display: block; }
            .cover.none { display: grid; place-items: center; color: var(--muted); font-size: 12px; }
            .title { font-weight: 700; font-size: 13px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
            .meta { color: var(--muted); font-size: 12px; }
            .read { margin-top: auto; font-weight: 700; font-size: 12.5px; color: var(--accent); }
            .hits { display: flex; flex-direction: column; gap: 8px; margin-bottom: 14px; }
            .hit { display: flex; gap: 10px; align-items: flex-start; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 8px; }
            .hit img, .hit .thumb { width: 48px; aspect-ratio: 3 / 4; object-fit: cover; border-radius: 6px; background: var(--line); flex: none; }
            .hit .body { flex: 1; min-width: 0; }
            .hit .snippet { color: var(--muted); font-size: 12.5px; margin-top: 2px; }
            button.open { font: inherit; font-weight: 700; font-size: 12.5px; border: 0; border-radius: 8px; padding: 7px 12px; cursor: pointer; background: var(--accent); color: #fff; white-space: nowrap; flex: none; }
            .one { display: flex; gap: 14px; align-items: flex-start; margin-bottom: 12px; }
            .one .cover { width: 120px; flex: none; }
            .one .title { font-size: 15px; -webkit-line-clamp: 4; }
            .pages { display: flex; flex-direction: column; border-top: 1px solid var(--line); }
            .page { display: flex; gap: 10px; padding: 7px 2px; border: 0; border-bottom: 1px solid var(--line); background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; }
            .page:hover, .page:focus-visible { background: var(--card); outline: none; }
            .page b { width: 44px; flex: none; color: var(--accent); }
            .page span { color: var(--muted); font-size: 12.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .words { color: var(--muted); font-size: 12.5px; white-space: pre-wrap; }
            .empty { color: var(--muted); }
            button.more { font: inherit; font-weight: 700; font-size: 12.5px; border: 1px solid var(--line); border-radius: 8px; padding: 7px 12px; cursor: pointer; background: none; color: var(--accent); margin: -6px 0 14px; }
        </style>
        <script type="module">
        // Draws the magazines tool's answer (the JSON in its text): covers, the pages a search found, an issue's pages, or
        // one page. Every value goes in as text, never as HTML; every button opens a link on the website.
        const FIRST_HITS = 5;
        let app = null;
        const root = () => document.getElementById('root');

        function el(tag, className, text) {
            const node = document.createElement(tag);
            if (className) node.className = className;
            if (text !== undefined && text !== null) node.textContent = String(text);
            return node;
        }

        function open(url) {
            if (!url) return;
            const fallback = () => window.open(url, '_blank', 'noopener');
            try {
                const asked = app?.openLink?.({ url });
                if (asked && typeof asked.catch === 'function') asked.catch(fallback); else if (!asked) fallback();
            } catch (e) {
                fallback();
            }
        }

        function cover(src, title, className = 'cover') {
            if (!src) return el('div', className + ' none', 'No cover');
            const img = el('img', className);
            img.alt = 'Cover of ' + (title || 'the issue');
            img.loading = 'lazy';
            img.src = src;
            img.onerror = () => img.replaceWith(el('div', className + ' none', 'No cover'));
            return img;
        }

        function meta(m) {
            return [m.city, m.year, m.pages ? m.pages + ' pages' : null].filter(Boolean).join(' · ');
        }

        function issueCard(m) {
            const card = el('button', 'issue');
            card.type = 'button';
            card.title = 'Read “' + m.title + '” on filipinohomes.com';
            card.append(cover(m.cover, m.title), el('div', 'title', m.title), el('div', 'meta', meta(m)), el('div', 'read', 'Read →'));
            card.addEventListener('click', () => open(m.link));
            return card;
        }

        function covers(list) {
            const by = {};
            for (const m of list || []) by[m.id] = m;
            return by;
        }

        function drawList(data) {
            const box = root();
            const byId = covers(data.magazines);
            const hits = data.found_in_pages || [];
            if (hits.length) {
                box.append(el('h2', '', 'Found on ' + (hits.length === 1 ? 'this page' : 'these ' + hits.length + ' pages')));
                const list = el('div', 'hits');
                hits.forEach((p, i) => {
                    const row = el('div', 'hit');
                    row.append(cover(byId[p.magazine_id]?.cover, p.title, 'thumb'));
                    const body = el('div', 'body');
                    body.append(el('div', 'title', p.title), el('div', 'meta', 'Page ' + p.page + (p.mentions > 1 ? ' · ' + p.mentions + ' mentions' : '')), el('div', 'snippet', p.snippet));
                    const button = el('button', 'open', 'Open page ' + p.page);
                    button.type = 'button';
                    button.addEventListener('click', () => open(p.link));
                    row.append(body, button);
                    // The best few first; the rest behind "Show all".
                    if (i >= FIRST_HITS) row.hidden = true;
                    list.append(row);
                });
                box.append(list);
                if (hits.length > FIRST_HITS) {
                    const more = el('button', 'more', 'Show all ' + hits.length + ' pages');
                    more.type = 'button';
                    more.addEventListener('click', () => {
                        list.querySelectorAll('.hit[hidden]').forEach((row) => { row.hidden = false; });
                        more.remove();
                        app?.autoResize?.();
                    });
                    box.append(more);
                }
            }
            const issues = data.magazines || [];
            if (!issues.length) {
                box.append(el('p', 'empty', 'No magazine matches.'));
                return;
            }
            box.append(el('h2', '', issues.length === 1 ? 'The issue' : (data.total > issues.length ? issues.length + ' of ' + data.total + ' issues' : issues.length + ' issues')));
            const grid = el('div', 'grid');
            for (const m of issues) grid.append(issueCard(m));
            box.append(grid);
        }

        function drawIssue(data) {
            const m = data.magazine;
            const head = el('div', 'one');
            const text = el('div', 'body');
            const read = el('button', 'open', data.page ? 'Open page ' + data.page.page : 'Read the issue');
            read.type = 'button';
            read.addEventListener('click', () => open(data.page ? data.page.link : m.link));
            text.append(el('div', 'title', m.title), el('div', 'meta', meta(m)), el('p', 'meta', m.description && m.description !== m.title ? m.description : ''), read);
            head.append(cover(m.cover, m.title), text);
            root().append(head);

            if (data.page) {
                const words = String(data.page.words || '');
                root().append(el('h2', '', 'Page ' + data.page.page), el('div', 'words', words.length > 600 ? words.slice(0, 600) + '…' : words));
                return;
            }
            const contents = data.contents || [];
            if (!contents.length) return;
            root().append(el('h2', '', 'Pages'));
            const pages = el('div', 'pages');
            for (const c of contents) {
                const row = el('button', 'page');
                row.type = 'button';
                row.append(el('b', '', 'p. ' + c.page), el('span', '', c.begins));
                row.addEventListener('click', () => open(c.link));
                pages.append(row);
            }
            root().append(pages);
        }

        function draw(result) {
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            root().replaceChildren();
            if (result.isError) {
                root().append(el('p', 'empty', text));
                return;
            }
            let data;
            try { data = JSON.parse(text); } catch (e) { return; }
            if (data.magazine) drawIssue(data); else drawList(data);
            app?.autoResize?.();
        }

        createMcpApp(async (mcp) => {
            app = mcp;
            mcp.onToolResult((params) => draw(params));
            mcp.autoResize?.();
        });
        </script>
    </x-slot:head>

    <div id="root"><p class="empty">Loading the magazines…</p></div>
</x-mcp::app>
