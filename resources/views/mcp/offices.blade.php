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
            body { margin: 0; padding: 12px; font: 14px/1.45 var(--font-sans, system-ui, -apple-system, "Segoe UI", sans-serif); color: var(--ink); background: var(--bg); }
            h1 { font-size: 15px; margin: 0; }
            .sub, .meta { color: var(--muted); font-size: 12.5px; }
            .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; margin-top: 10px; }
            .card { display: flex; flex-direction: column; gap: 6px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 10px; }
            .photo { width: calc(100% + 20px); margin: -10px -10px 2px; aspect-ratio: 16 / 9; object-fit: cover; border-radius: 12px 12px 0 0; background: var(--line); display: block; }
            .top { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
            .title { font-weight: 800; font-size: 14px; line-height: 1.3; }
            .far { font-size: 13px; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
            .chips { display: flex; gap: 5px; flex-wrap: wrap; }
            .chip { font-size: 11px; font-weight: 700; border: 1px solid var(--line); border-radius: 999px; padding: 2px 8px; color: var(--muted); }
            .chip.hq { background: var(--accent); border-color: var(--accent); color: #fff; }
            .facts { font-size: 12.5px; }
            .buttons { margin-top: auto; display: flex; gap: 6px; flex-wrap: wrap; }
            button { font: inherit; font-weight: 700; font-size: 12.5px; border-radius: 8px; padding: 7px 14px; cursor: pointer; }
            button.open { border: 0; background: var(--accent); color: #fff; }
            button.go { border: 1px solid var(--line); background: transparent; color: var(--ink); }
            .notes { margin-top: 10px; display: flex; flex-direction: column; gap: 4px; }
            .empty { color: var(--muted); }
        </style>
        <script type="module">
        // Draws find_offices' answer (the JSON in its text) as cards. Values go in as text, never as HTML; a card opens
        // only the office's page on the website or its directions on Google Maps.
        let app = null;
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; };

        function open(url) {
            if (!url) return;
            const fallback = () => window.open(url, '_blank', 'noopener');
            try { const asked = app?.openLink?.({ url }); if (asked?.catch) asked.catch(fallback); else if (!asked) fallback(); } catch (e) { fallback(); }
        }

        function button(cls, label, title, url) {
            const b = el('button', cls, label);
            b.type = 'button';
            b.title = title;
            b.addEventListener('click', () => open(url));
            return b;
        }

        function card(r) {
            const c = el('div', 'card');
            if (r.photo) {
                const img = el('img', 'photo');
                img.alt = r.name || 'Office photo';
                img.loading = 'lazy';
                img.src = r.photo;
                img.onerror = () => img.remove();
                c.append(img);
            }
            const top = el('div', 'top');
            top.append(el('div', 'title', r.name || 'Office'));
            if (typeof r.distance_km === 'number') top.append(el('div', 'far', r.distance_km.toLocaleString('en-PH', { maximumFractionDigits: 1 }) + ' km'));
            c.append(top);
            const chips = el('div', 'chips');
            chips.append(el('span', r.kind === 'Headquarters' ? 'chip hq' : 'chip', r.kind || 'Branch office'));
            if ('distance_km' in r && r.distance_km === null) chips.append(el('span', 'chip', 'No map pin'));
            c.append(chips);
            if (r.address) c.append(el('div', 'facts', r.address));
            if (r.contact_person) c.append(el('div', 'meta', 'Contact: ' + r.contact_person));
            if (r.opening_hours) c.append(el('div', 'meta', r.opening_hours));
            const buttons = el('div', 'buttons');
            if (r.link) buttons.append(button('open', 'Open', 'Open the office page on filipinohomes.com (phone numbers and email are there)', r.link));
            if (r.directions) buttons.append(button('go', 'Directions', 'Directions on Google Maps', r.directions));
            c.append(buttons);
            return c;
        }

        function searched(s) {
            if (!s) return '';
            return [s.name ? '“' + s.name + '”' : null, s.place ? 'nearest to ' + s.place : null, s.near ? 'nearest to the point given' : null].filter(Boolean).join(' · ');
        }

        function draw(result) {
            const root = document.getElementById('root');
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            root.replaceChildren();
            if (result.isError) { root.append(el('p', 'empty', text)); return; }
            let d; try { d = JSON.parse(text); } catch (e) { return; }
            const rows = d.rows || [];
            root.append(el('h1', '', rows.length ? rows.length + (d.more ? ' of ' + d.total_offices : '') + ' Filipino Homes office' + (rows.length === 1 && !d.more ? '' : 's') : 'No office fits that'));
            const s = searched(d.searched_for);
            if (s) root.append(el('div', 'sub', s));
            if (rows.length) { const grid = el('div', 'grid'); for (const r of rows) grid.append(card(r)); root.append(grid); }
            const notes = el('div', 'notes');
            for (const n of d.notes || []) if (!/^Our offices as /.test(n)) notes.append(el('div', 'meta', n));
            root.append(notes);
            app?.autoResize?.();
        }

        createMcpApp(async (mcp) => {
            app = mcp;
            mcp.onToolResult((params) => draw(params));
            mcp.autoResize?.();
        });
        </script>
    </x-slot:head>

    <div id="root"><p class="empty">Loading the offices…</p></div>
</x-mcp::app>
