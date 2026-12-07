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
            .photo { width: calc(100% + 20px); margin: -10px -10px 2px; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 12px 12px 0 0; background: var(--line); display: block; }
            .price { font-size: 17px; font-weight: 800; font-variant-numeric: tabular-nums; }
            .title { font-weight: 700; font-size: 13px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
            .chips { display: flex; gap: 5px; flex-wrap: wrap; }
            .chip { font-size: 11px; font-weight: 700; border: 1px solid var(--line); border-radius: 999px; padding: 2px 8px; color: var(--muted); }
            .chip.yours { background: var(--accent); border-color: var(--accent); color: #fff; }
            .facts { font-size: 12.5px; }
            button.agent { font: inherit; font-size: 12.5px; font-weight: 700; color: light-dark(var(--accent), #8db1ff); background: none; border: 0; padding: 0; text-align: left; cursor: pointer; }
            button.agent:hover { text-decoration: underline; }
            button.open { margin-top: auto; align-self: flex-start; font: inherit; font-weight: 700; font-size: 12.5px; border: 0; border-radius: 8px; padding: 7px 14px; cursor: pointer; background: var(--accent); color: #fff; }
            .notes { margin-top: 10px; display: flex; flex-direction: column; gap: 4px; }
            .empty { color: var(--muted); }
        </style>
        <script type="module">
        // Draws find_listings' answer (the JSON in its text) as cards. Values go in as text, never as HTML; the one
        // thing a card does is open the listing's page on the website.
        let app = null;
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; };
        const peso = (n) => '₱' + Math.round(Number(n)).toLocaleString('en-PH');
        const sqm = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 1 }) + ' sqm';

        function open(url) {
            if (!url) return;
            const fallback = () => window.open(url, '_blank', 'noopener');
            try { const asked = app?.openLink?.({ url }); if (asked?.catch) asked.catch(fallback); else if (!asked) fallback(); } catch (e) { fallback(); }
        }

        function searched(s) {
            if (!s) return '';
            const price = s.price ? [s.price.from ? 'from ' + peso(s.price.from) : null, s.price.to ? 'up to ' + peso(s.price.to) : null].filter(Boolean).join(' ') : null;
            return [s.type, s.category && s.category !== 'any' ? s.category : null, s.place, s.development, s.bedrooms ? s.bedrooms + ' bedrooms' : null, price].filter(Boolean).join(' · ');
        }

        function card(r) {
            const c = el('div', 'card');
            if (r.photo) {
                const img = el('img', 'photo');
                img.alt = r.name?.text || 'Listing photo';
                img.loading = 'lazy';
                img.src = r.photo;
                img.onerror = () => img.remove();
                c.append(img);
            }
            const price = el('div', 'price', r.price !== null && r.price !== undefined ? peso(r.price) + (r.category === 'For Rent' ? ' a month' : '') : 'Price on request');
            c.append(price);
            if (r.price_note) c.append(el('div', 'meta', r.price_note));
            c.append(el('div', 'title', r.name?.text || 'Listing'));
            const chips = el('div', 'chips');
            for (const t of [r.category, r.subtype || r.type]) if (t) chips.append(el('span', 'chip', t));
            if (r.yours) chips.append(el('span', 'chip yours', 'Yours'));
            c.append(chips);
            const facts = [
                r.bedrooms !== null && r.bedrooms !== undefined ? (r.bedrooms === 0 ? 'Studio' : r.bedrooms + ' bed') : null,
                r.bathrooms ? r.bathrooms + ' bath' : null,
                r.floor_area_sqm ? sqm(r.floor_area_sqm) + ' floor' : null,
                r.lot_area_sqm ? sqm(r.lot_area_sqm) + ' lot' : null,
            ].filter(Boolean).join(' · ');
            if (facts) c.append(el('div', 'facts', facts));
            const where = [r.location?.project, r.location?.barangay, r.location?.city].filter(Boolean).join(', ');
            if (where) c.append(el('div', 'meta', where));
            if (r.agent?.name) {
                const by = el('button', 'agent', 'Listed by ' + r.agent.name);
                by.type = 'button';
                by.title = 'Open ' + r.agent.name + '\'s profile on filipinohomes.com';
                by.addEventListener('click', () => open(r.agent.profile));
                c.append(by);
            }
            if (r.link) { const b = el('button', 'open', 'Open'); b.type = 'button'; b.title = 'Open the listing on filipinohomes.com'; b.addEventListener('click', () => open(r.link)); c.append(b); }
            return c;
        }

        function draw(result) {
            const root = document.getElementById('root');
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            root.replaceChildren();
            if (result.isError) { root.append(el('p', 'empty', text)); return; }
            let d; try { d = JSON.parse(text); } catch (e) { return; }
            const rows = d.rows || [];
            root.append(el('h1', '', rows.length ? rows.length + (d.more ? '+' : '') + ' Filipino Homes listing' + (rows.length === 1 ? '' : 's') : 'No listing fits that'));
            const s = searched(d.searched_for);
            if (s) root.append(el('div', 'sub', s));
            if (rows.length) { const grid = el('div', 'grid'); for (const r of rows) grid.append(card(r)); root.append(grid); }
            const notes = el('div', 'notes');
            for (const n of d.notes || []) notes.append(el('div', 'meta', n));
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

    <div id="root"><p class="empty">Loading the listings…</p></div>
</x-mcp::app>
