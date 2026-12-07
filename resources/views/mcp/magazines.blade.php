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
            .phead { display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; margin: 6px 0 6px; }
            .phead .title { font-size: 14px; }
            .phead .more { margin: 0 0 0 auto; }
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

        function pageRow(thumb, title, line, snippet, label, link) {
            const row = el('div', 'hit');
            row.append(cover(thumb, title, 'thumb'));
            const body = el('div', 'body');
            body.append(el('div', 'title', title), el('div', 'meta', line));
            if (snippet) body.append(el('div', 'snippet', snippet));
            row.append(body);
            if (link) {
                const button = el('button', 'open', label);
                button.type = 'button';
                button.addEventListener('click', () => open(link));
                row.append(button);
            }
            return row;
        }

        function peso(n) {
            return n === null || n === undefined ? '' : '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 0 });
        }

        // The developments the pages name, and our live listings in each.
        function drawProjects(projects) {
            if (!projects?.length) return;
            const box = root();
            box.append(el('h2', '', 'Our listings in these developments'));
            for (const p of projects) {
                const head = el('div', 'phead');
                head.append(el('div', 'title', p.project), el('div', 'meta', [p.where, p.listings_total ? p.listings_total + ' live listing' + (p.listings_total === 1 ? '' : 's') : 'no live listing yet'].filter(Boolean).join(' · ')));
                if (p.link) {
                    const all = el('button', 'more', 'See the development');
                    all.type = 'button';
                    all.addEventListener('click', () => open(p.link));
                    head.append(all);
                }
                box.append(head);
                const list = el('div', 'hits');
                for (const l of p.listings || []) {
                    list.append(pageRow(l.photo, l.title?.text || 'Listing', [peso(l.price), l.category].filter(Boolean).join(' · '), '', 'Open', l.link));
                }
                box.append(list);
            }
        }

        // "Was I in a magazine?": each agent with the pages that name them.
        function drawFeatured(data) {
            const box = root();
            const agents = data.featured || [];
            if (!agents.length) {
                box.append(el('p', 'empty', (data.notes || [])[0] || 'Not named in the magazines yet.'));
                return;
            }
            box.append(el('h2', '', 'Featured in the magazines'));
            for (const a of agents) {
                const head = el('div', 'phead');
                const total = a.pages_total ?? a.pages.length;
                head.append(el('div', 'title', a.name), el('div', 'meta', total + ' page' + (total === 1 ? '' : 's')));
                const profile = el('button', 'more', 'Profile');
                profile.type = 'button';
                profile.addEventListener('click', () => open(a.profile));
                head.append(profile);
                box.append(head);
                const list = el('div', 'hits');
                a.pages.forEach((f, i) => {
                    const row = pageRow(f.cover, f.title, 'Page ' + f.page + (f.kind === 'mention' ? ' · named in a list' : ' · featured'), f.snippet, 'Open page ' + f.page, f.link);
                    // Two pages each at first, so a list of agents stays short.
                    if (agents.length > 1 && i >= 2) row.hidden = true;
                    list.append(row);
                });
                box.append(list);
                const hiddenRows = list.querySelectorAll('.hit[hidden]').length;
                if (hiddenRows) {
                    const more = el('button', 'more', 'Show ' + hiddenRows + ' more');
                    more.type = 'button';
                    more.addEventListener('click', () => { list.querySelectorAll('.hit[hidden]').forEach((r) => { r.hidden = false; }); more.remove(); app?.autoResize?.(); });
                    box.append(more);
                }
            }
        }

        // The admins' check: what needs fixing, each issue a way to it.
        function drawHealth(data) {
            const h = data.health;
            const box = root();
            const sections = [
                ['No city', h.no_city, 'The website\'s “Filter by city” cannot find these.'],
                ['Pictures only', h.pictures_only, 'Hardly any words, so searches will not find what is inside.'],
                ['Not read yet', h.not_read, 'Their words are read within the hour.'],
                ['Could not be read', h.could_not_be_read, ''],
                ['No year', h.no_year, ''],
                ['No cover', h.no_cover, ''],
                ['No PDF', h.no_pdf, ''],
            ];
            let problems = 0;
            for (const group of h.same_words || []) {
                problems++;
                box.append(el('h2', '', 'Same PDF in ' + group.length + ' issues'), el('p', 'meta', 'One of them probably has the wrong PDF.'));
                const list = el('div', 'hits');
                for (const m of group) list.append(pageRow(m.cover, m.title, '#' + m.id, '', 'Open', m.link));
                box.append(list);
            }
            for (const [label, items, why] of sections) {
                if (!items?.length) continue;
                problems++;
                box.append(el('h2', '', label + ' (' + items.length + ')'));
                if (why) box.append(el('p', 'meta', why));
                const list = el('div', 'hits');
                for (const m of items) list.append(pageRow(m.cover, m.title, m.error ? m.error : '#' + m.id, '', 'Open', m.link));
                box.append(list);
            }
            if (!problems) box.append(el('p', 'empty', 'All ' + h.issues + ' issues look fine.'));
            if (data.dashboard) {
                const fix = el('button', 'open', 'Open the Magazines page');
                fix.type = 'button';
                fix.addEventListener('click', () => open(data.dashboard));
                box.append(fix);
            }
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
            if (data.health) drawHealth(data);
            else if (data.featured) drawFeatured(data);
            else if (data.magazine) drawIssue(data);
            else drawList(data);
            drawProjects(data.projects);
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
